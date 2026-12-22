<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\AttendanceFlagService;
use IMS\Module\Attendance\DailyAttendanceRepository;
use IMS\Module\Attendance\HolidayCalendar;
use IMS\Module\Attendance\HolidaySettings;
use IMS\Module\Attendance\MonthlySummaryService;
use IMS\Module\Attendance\SalaryCycleSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給休暇申請と勤怠の食い違いを防ぐ（05 §4.1・03 §2.4。Phase 5j-2。2026-12-17 ユーザー確認済み）。
 *
 * 判定は PaidLeaveCheck（純粋関数）。ここはデータを集めて、各処理へフックでつなぐだけ。
 * ・ims_approval_submit_check（05 の提出）… 法定休日を含む申請・勤怠を提出済みの月度の申請・
 *   本人のほかの有給休暇申請（審査中・差し戻し・決裁済み）と対象日が重なる申請（5ab-1）を受け付けない。
 * ・ims_monthly_summary_submit_check（03 の勤怠提出）… 決裁前の有給・残業・遅刻早退の申請がある月度は提出させない（5k で残業・遅刻早退も）。
 * ・承認待ちの詳細画面 … review_notes() で、法定休日・提出済みの月度・対象日の別の勤怠フラグを注意として出す。
 * ・ims_approval_confirm_linkage（05 の決裁完了・5j-3）… 上の3つにあたれば決裁させない。あたらなければ対象日の勤怠フラグを
 *   有給・半日休・時間休に書き換え、書き換える前の値を '_rollback_snapshot' に残す（5l の取消で元に戻す）。
 *   決裁と同じトランザクションの中で動き、1日でも失敗したら全体を戻す。
 * ・ims_attendance_flag_locks（03 の月次勤務表・5w）… 決裁済みの有給休暇申請の日は、勤務表からフラグを変えさせない。
 * ・ims_attendance_paid_leave_apply_url（03 の月次勤務表・5w）… 有給などを選んだときに開く申請画面の URL。
 * ・ims_approval_cancel_linkage（05 の管理者取消・5l-2）… '_rollback_snapshot' の値に勤怠フラグを戻す。
 *   勤怠を提出済みの月度にかかる、または決裁のあとで勤怠が書き換えられた日があれば、取り消させない。
 * 03 の作りは変えない（03 にもとからある提出チェックの受け口を使う）。
 *
 * 5z-9（09 有給管理とのつながり。09 §6）：09 の PaidLeaveRequestService を呼ぶ（09 は 05 を知らない）。
 * ・ims_paid_leave_pending（09）… 本人の審査中・差し戻しの有給休暇申請の分を「申請中」として渡す。
 * ・提出時と決裁時 … 時間休の年間上限（5日分）を超える申請は受け付けない／決裁させない。
 * ・残日数が足りない申請は止めない。提出したあとの画面と、承認待ちの詳細画面に注意を出す（balance_warning）。
 * 5z-10：ims_paid_leave_usage_refs（09）… 09 の取得の一覧（詳細・管理簿・CSV）に、その日のもとになった決裁済みの申請番号を渡す。
 */
final class PaidLeaveGuard
{
    public static function init(): void
    {
        add_filter('ims_approval_submit_check', [self::class, 'filter_approval_submit'], 10, 5);
        add_filter('ims_paid_leave_pending', [self::class, 'filter_pending'], 10, 3);
        add_filter('ims_paid_leave_usage_refs', [self::class, 'filter_usage_refs'], 10, 3);
        add_filter('ims_monthly_summary_submit_check', [self::class, 'filter_monthly_submit'], 20, 3);
        add_filter('ims_approval_confirm_linkage', [self::class, 'filter_confirm_linkage'], 10, 2);
        add_filter('ims_approval_cancel_linkage', [self::class, 'filter_cancel_linkage'], 10, 2);
        add_filter('ims_attendance_flag_locks', [self::class, 'filter_flag_locks'], 10, 4);
        add_filter('ims_attendance_paid_leave_apply_url', [self::class, 'filter_apply_url'], 10, 3);
    }

    /**
     * 03 の月次勤務表で、決裁済みの有給休暇申請の日はフラグを変えられないようにする（03 §3.2・5w）。
     *
     * @param mixed $locks
     * @return array<string, string>
     */
    public static function filter_flag_locks($locks, int $user_id, string $start, string $end): array
    {
        $locks = is_array($locks) ? $locks : [];
        return $locks + PaidLeaveCheck::flag_locks(ApprovalRepository::confirmed_paid_leaves_for_user($user_id, $start, $end), $start, $end);
    }

    /**
     * 03 の月次勤務表で有給・半日休・時間休を選んだときに開く、有給休暇申請の画面（対象日・区分を入れた状態。5w）。
     *
     * @param mixed $url
     */
    public static function filter_apply_url($url, string $date, string $flag): string
    {
        $leave_type = PaidLeaveCheck::leave_type_for_flag($flag);
        if ($leave_type === null) {
            return is_string($url) ? $url : '';
        }
        return ApprovalPage::url(['apply' => ApprovalTypeCatalog::PAID_LEAVE, 'leave_type' => $leave_type, 'date' => $date]);
    }

    /**
     * 05 の提出時。有給休暇の申請だけを見る。
     *
     * @param mixed                 $result   他のチェックの結果（エラーが既にあればそれを優先する）
     * @param array<string, string> $meta     入力チェック済みの入力
     * @return mixed|\WP_Error
     */
    public static function filter_approval_submit($result, int $user_id, string $form_key, array $meta, ?int $approval_id = null)
    {
        if (is_wp_error($result) || $form_key !== ApprovalTypeCatalog::PAID_LEAVE) {
            return $result;
        }
        $start = (string) ($meta['leave_start_date'] ?? '');
        $end   = (string) ($meta['leave_end_date'] ?? $start);

        $message = PaidLeaveCheck::legal_holiday_message(self::legal_dates($start, $end))
            ?? PaidLeaveCheck::locked_month_message(self::locked_months($user_id, $start, $end))
            ?? PaidLeaveCheck::overlap_message(self::other_applications($user_id, $start, $end, (int) $approval_id), $start, $end);
        if ($message !== null) {
            return new \WP_Error('validation', '入力内容を確認してください。', ['errors' => ['leave_start_date' => $message]]);
        }
        // 時間休の年間上限（09 §4.5・§6）。本人のほかの申請中の分も含めて数える。
        $hourly = self::hourly_limit_message($user_id, $meta, (int) $approval_id, true);
        if ($hourly !== null) {
            return new \WP_Error('validation', '入力内容を確認してください。', ['errors' => ['leave_time_start' => $hourly]]);
        }
        return $result;
    }

    /**
     * 03 の勤怠提出時。その月度に重なる、決裁前（審査中・差し戻し）の有給・残業・遅刻早退の申請があれば止める。
     *
     * @param mixed $result
     * @return mixed|\WP_Error
     */
    public static function filter_monthly_submit($result, int $user_id, string $year_month)
    {
        if (is_wp_error($result)) {
            return $result;
        }
        $period  = SalaryCycleSettings::period_for_year_month($year_month);
        $message = PaidLeaveCheck::pending_application_message(ApprovalRepository::open_attendance_applications_for_user($user_id), $period['start'], $period['end']);
        return $message === null ? $result : new \WP_Error('pending_application', $message);
    }

    /**
     * 05 の決裁完了時（ApprovalRepository::apply_decision のトランザクションの中）。有給休暇の申請だけを扱う。
     *
     * @param true|\WP_Error       $result   他の連動の結果（true 以外ならそのまま返す）
     * @param array<string, mixed> $approval 決裁直前の wp_approvals の行
     * @return true|\WP_Error
     */
    public static function filter_confirm_linkage($result, array $approval)
    {
        if ($result !== true) {
            return $result;
        }
        $id  = (int) ($approval['id'] ?? 0);
        $row = ApprovalRepository::find_with_type($id);
        if ($row === null || (string) $row['type_code'] !== ApprovalTypeCatalog::PAID_LEAVE) {
            return true;
        }

        $user_id = (int) $approval['user_id'];
        $input   = ApprovalRepository::input_meta($id);
        $type    = (string) ($input['leave_type'] ?? '');
        $start   = (string) ($input['leave_start_date'] ?? '');
        $end     = (string) ($input['leave_end_date'] ?? $start);
        $flag    = PaidLeaveCheck::target_flag($type);
        $minutes = PaidLeaveCheck::hourly_minutes($type, (string) ($input['leave_hours'] ?? ''));
        $dates   = PaidLeaveCheck::dates_between($start, $end);
        if ($flag === null || $dates === [] || ($type === 'hourly' && $minutes === null)) {
            return new \WP_Error('linkage_failed', '申請内容（区分・期間）が読み取れないため、勤怠に反映できません。管理者に連絡してください。');
        }

        $message = PaidLeaveCheck::confirm_block_message(array_values(array_filter([
            PaidLeaveCheck::legal_holiday_message(self::legal_dates($start, $end)),
            PaidLeaveCheck::locked_month_message(self::locked_months($user_id, $start, $end)),
            PaidLeaveCheck::flag_conflict_message(PaidLeaveCheck::flag_conflicts(DailyAttendanceRepository::flags_in_range($user_id, $start, $end))),
            self::hourly_limit_message($user_id, $input, $id, false), // 決裁の時点の時間休の残りで確かめ直す（5z-9）
        ])));
        if ($message !== null) {
            return new \WP_Error('linkage_blocked', $message);
        }

        $previous = [];
        foreach ($dates as $date) {
            $previous[$date] = DailyAttendanceRepository::find($user_id, $date);
        }
        PaidLeaveTravelNotice::begin($id, $user_id); // 04 が通勤交通費を0円にした日を集める（5o-3。決裁が確定したらお知らせにする）
        try {
            foreach ($dates as $date) {
                $set = AttendanceFlagService::set_flag($user_id, $date, $flag, $minutes);
                if (is_wp_error($set)) {
                    return new \WP_Error('linkage_failed', PaidLeaveCheck::date_label($date) . 'の勤怠に反映できませんでした（' . $set->get_error_message() . '）。承認は取り消しました。');
                }
            }
        } finally {
            PaidLeaveTravelNotice::end();
        }
        if (!ApprovalRepository::save_rollback_snapshot($id, PaidLeaveCheck::rollback_snapshot($flag, $minutes, $previous))) {
            return new \WP_Error('linkage_failed', '決裁に伴う処理に失敗したため、承認を取り消しました。管理者に連絡してください。');
        }
        return true;
    }

    /**
     * 05 の管理者取消時（ApprovalRepository::apply_cancel のトランザクションの中）。有給休暇の申請だけを扱う。
     * 決裁完了で勤怠に反映していない（記録が無い）申請は、戻すものが無いので何もしない。
     *
     * @param true|\WP_Error       $result
     * @param array<string, mixed> $approval 取消直前の wp_approvals の行
     * @return true|\WP_Error
     */
    public static function filter_cancel_linkage($result, array $approval)
    {
        if ($result !== true) {
            return $result;
        }
        $id       = (int) ($approval['id'] ?? 0);
        $snapshot = json_decode((string) ApprovalRepository::rollback_snapshot($id), true);
        if (!is_array($snapshot) || ($snapshot['type'] ?? '') !== ApprovalTypeCatalog::PAID_LEAVE) {
            return true;
        }
        $user_id = (int) $approval['user_id'];
        $dates   = array_map(static fn ($d): string => (string) ($d['date'] ?? ''), (array) ($snapshot['days'] ?? []));
        if ($dates === []) {
            return true;
        }
        sort($dates);

        $current = [];
        foreach ($dates as $date) {
            $current[$date] = DailyAttendanceRepository::find($user_id, $date);
        }
        $plan    = PaidLeaveCheck::rollback_plan($snapshot, $current);
        $message = PaidLeaveCheck::cancel_block_message(array_values(array_filter([
            PaidLeaveCheck::cancel_locked_message(self::locked_months($user_id, $dates[0], $dates[count($dates) - 1])),
            PaidLeaveCheck::changed_after_message($plan['conflicts']),
        ])));
        if ($message !== null) {
            return new \WP_Error('linkage_blocked', $message);
        }

        foreach ($plan['restore'] as $r) {
            $set = AttendanceFlagService::restore_flag($user_id, $r['date'], $r['flag'], $r['minutes']);
            if (is_wp_error($set)) {
                return new \WP_Error('linkage_failed', PaidLeaveCheck::date_label($r['date']) . 'の勤怠を元に戻せませんでした（' . $set->get_error_message() . '）。取消はしていません。');
            }
        }
        return true;
    }

    /**
     * 承認待ちの詳細画面に出す注意（有給休暇の申請だけ）。何も無ければ空配列。
     *
     * @param array<string, string> $input
     * @return array<int, string>
     */
    public static function review_notes(int $applicant_id, string $form_key, array $input, int $approval_id = 0): array
    {
        if ($form_key !== ApprovalTypeCatalog::PAID_LEAVE) {
            return [];
        }
        $start = (string) ($input['leave_start_date'] ?? '');
        $end   = (string) ($input['leave_end_date'] ?? $start);
        $dates = PaidLeaveCheck::dates_between($start, $end);
        if ($dates === []) {
            return [];
        }
        return array_values(array_filter([
            PaidLeaveCheck::legal_holiday_message(self::legal_dates($start, $end)),
            PaidLeaveCheck::locked_month_message(self::locked_months($applicant_id, $start, $end)),
            PaidLeaveCheck::flag_conflict_message(PaidLeaveCheck::flag_conflicts(DailyAttendanceRepository::flags_in_range($applicant_id, $start, $end))),
            self::hourly_limit_message($applicant_id, $input, $approval_id, false),
        ]));
    }

    // ── 09 有給管理とのつながり（5z-9） ─────────────────────────

    /**
     * 09 へ、本人の審査中・差し戻しの有給休暇申請の分を渡す（フィルタ ims_paid_leave_pending）。
     *
     * @param mixed $usages
     * @return array<int, array{date:string, kind:string, hours:int}>
     */
    public static function filter_pending($usages, $user_id, $exclude_id = 0): array
    {
        $usages = is_array($usages) ? $usages : [];
        foreach (ApprovalRepository::open_paid_leave_inputs_for_user((int) $user_id, (int) $exclude_id) as $r) {
            $usages = array_merge($usages, PaidLeaveCheck::request_usages((string) $r['leave_type'], (string) $r['start_date'], (string) $r['end_date'], (string) $r['leave_hours']));
        }
        return $usages;
    }

    /**
     * 09 へ、決裁済みの有給休暇申請の申請番号を日付ごとに渡す（フィルタ ims_paid_leave_usage_refs。5z-10）。
     * 同じ日に決裁済みの申請が2件あることは無い（決裁時に別の勤怠フラグがあれば止めるため）が、あれば新しい申請を出す。
     *
     * @param mixed           $refs
     * @param array<int, int> $user_ids
     * @return array<int, array<string, int>> 社員ID => [日付 => 申請番号]
     */
    public static function filter_usage_refs($refs, $user_ids, $from = ''): array
    {
        $refs = is_array($refs) ? $refs : [];
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $from) ? (string) $from : '0000-00-00';
        foreach (ApprovalRepository::confirmed_paid_leaves_for_users((array) $user_ids, $from) as $r) {
            foreach (PaidLeaveCheck::dates_between((string) $r['start_date'], (string) $r['end_date']) as $date) {
                $refs[(int) $r['user_id']][$date] = (int) $r['id'];
            }
        }
        return $refs;
    }

    /**
     * 残日数が足りないときの注意（止めない。09 §6）。足りていれば・有給を管理していない人なら null。
     *
     * @param array<string, string> $input        申請の入力
     * @param bool                  $for_approver 承認者向け（決裁の時点の残日数で見る。ほかの申請中の分は引かない）か、
     *                                            申請者向け（提出したあと。本人のほかの申請中の分も引く）か
     */
    public static function balance_warning(int $user_id, array $input, int $approval_id, bool $for_approver): ?string
    {
        $eval = self::paid_leave_ready() ? \IMS\Module\PaidLeave\PaidLeaveRequestService::evaluate($user_id, self::usages_of($input), $approval_id, !$for_approver) : null;
        if ($eval === null || $eval['warning'] === null) {
            return null;
        }
        return $for_approver
            ? '決裁すると、申請者の有給の残日数が ' . $eval['after_label'] . ' になります（' . $eval['request_label'] . ' の申請に対して足りません）。決裁はできます。'
            : $eval['warning'] . '（申請後の残日数：' . $eval['after_label'] . '）';
    }

    /**
     * 申請画面に出す、いま申請できる残り（09 §6）。有給を管理していない人なら null。
     *
     * @return array<string, mixed>|null
     */
    public static function balance_overview(int $user_id, int $exclude_id): ?array
    {
        return self::paid_leave_ready() ? \IMS\Module\PaidLeave\PaidLeaveRequestService::overview($user_id, $exclude_id) : null;
    }

    /** 09（有給管理）が使えるか。無ければ残日数・時間休の上限は見ない（05 だけでも動くように）。 */
    private static function paid_leave_ready(): bool
    {
        return class_exists(\IMS\Module\PaidLeave\PaidLeaveRequestService::class);
    }

    /** @param array<string, string> $input */
    private static function hourly_limit_message(int $user_id, array $input, int $approval_id, bool $with_pending): ?string
    {
        if ((string) ($input['leave_type'] ?? '') !== 'hourly' || !self::paid_leave_ready()) {
            return null;
        }
        $eval = \IMS\Module\PaidLeave\PaidLeaveRequestService::evaluate($user_id, self::usages_of($input), $approval_id, $with_pending);
        return $eval['hourly_error'] ?? null;
    }

    /**
     * @param array<string, string> $input
     * @return array<int, array{date:string, kind:string, hours:int}>
     */
    private static function usages_of(array $input): array
    {
        $start = (string) ($input['leave_start_date'] ?? '');
        return PaidLeaveCheck::request_usages((string) ($input['leave_type'] ?? ''), $start, (string) ($input['leave_end_date'] ?? $start), (string) ($input['leave_hours'] ?? ''));
    }

    /**
     * 本人のほかの有給休暇申請（審査中・差し戻しと、期間に重なる決裁済み）。$exclude_id（再提出する申請自身）は除く。
     *
     * @return array<int, array{id:int|string, status:string, start_date:?string, end_date:?string}>
     */
    private static function other_applications(int $user_id, string $start, string $end, int $exclude_id): array
    {
        $open = array_filter(
            ApprovalRepository::open_attendance_applications_for_user($user_id),
            static fn (array $r): bool => (string) $r['type_code'] === ApprovalTypeCatalog::PAID_LEAVE && (int) $r['id'] !== $exclude_id
        );
        $confirmed = array_map(
            static fn (array $r): array => $r + ['status' => ApprovalStateMachine::CONFIRMED],
            ApprovalRepository::confirmed_paid_leaves_for_user($user_id, $start, $end)
        );
        return array_merge(array_values($open), $confirmed);
    }

    /** @return array<int, string> */
    private static function legal_dates(string $start, string $end): array
    {
        return HolidayCalendar::legal_dates_between($start, $end, HolidaySettings::legal_weekday());
    }

    /** @return array<int, string> 期間にかかる月度のうち、勤怠を提出済み（以降）のもの */
    private static function locked_months(int $user_id, string $start, string $end): array
    {
        $months = [];
        foreach (PaidLeaveCheck::dates_between($start, $end) as $date) {
            $months[SalaryCycleSettings::year_month_for_date($date)] = true;
        }
        $locked = [];
        foreach (array_keys($months) as $ym) {
            if (!MonthlySummaryService::is_editable($user_id, $ym)) {
                $locked[] = $ym;
            }
        }
        sort($locked);
        return $locked;
    }
}
