<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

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
 * ・ims_approval_submit_check（05 の提出）… 法定休日を含む申請・勤怠を提出済みの月度の申請を受け付けない。
 * ・ims_monthly_summary_submit_check（03 の勤怠提出）… 承認待ちの有給申請がある月度は提出させない。
 * ・承認待ちの詳細画面 … review_notes() で、法定休日・提出済みの月度・対象日の別の勤怠フラグを注意として出す。
 * 03 の作りは変えない（03 にもとからある提出チェックの受け口を使う）。
 */
final class PaidLeaveGuard
{
    public static function init(): void
    {
        add_filter('ims_approval_submit_check', [self::class, 'filter_approval_submit'], 10, 4);
        add_filter('ims_monthly_summary_submit_check', [self::class, 'filter_monthly_submit'], 20, 3);
    }

    /**
     * 05 の提出時。有給休暇の申請だけを見る。
     *
     * @param mixed                 $result   他のチェックの結果（エラーが既にあればそれを優先する）
     * @param array<string, string> $meta     入力チェック済みの入力
     * @return mixed|\WP_Error
     */
    public static function filter_approval_submit($result, int $user_id, string $form_key, array $meta)
    {
        if (is_wp_error($result) || $form_key !== ApprovalTypeCatalog::PAID_LEAVE) {
            return $result;
        }
        $start = (string) ($meta['leave_start_date'] ?? '');
        $end   = (string) ($meta['leave_end_date'] ?? $start);

        $message = PaidLeaveCheck::legal_holiday_message(self::legal_dates($start, $end))
            ?? PaidLeaveCheck::locked_month_message(self::locked_months($user_id, $start, $end));
        if ($message === null) {
            return $result;
        }
        return new \WP_Error('validation', '入力内容を確認してください。', ['errors' => ['leave_start_date' => $message]]);
    }

    /**
     * 03 の勤怠提出時。その月度に重なる、承認待ち（審査中・差し戻し）の有給申請があれば止める。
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
        $message = PaidLeaveCheck::pending_leave_message(ApprovalRepository::open_leaves_for_user($user_id), $period['start'], $period['end']);
        return $message === null ? $result : new \WP_Error('pending_paid_leave', $message);
    }

    /**
     * 承認待ちの詳細画面に出す注意（有給休暇の申請だけ）。何も無ければ空配列。
     *
     * @param array<string, string> $input
     * @return array<int, string>
     */
    public static function review_notes(int $applicant_id, string $form_key, array $input): array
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
        ]));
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
