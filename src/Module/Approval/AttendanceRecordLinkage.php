<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\DailyAttendanceRepository;
use IMS\Module\Attendance\MonthlySummaryService;
use IMS\Module\Attendance\SalaryCycleSettings;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 遅刻・早退申請と残業申請の決裁完了で勤怠に記録する（05 §4.1・03 §6.4。Phase 5k）。
 *
 * 計算は AttendanceRecordCalculator（純粋関数）。ここはデータを集めて、各処理へフックでつなぐだけ。
 * ・ims_approval_submit_check（05 の提出）… 対象日の月度の勤怠が提出済み（以降）なら受け付けない（有給と同じ考え方）。
 * ・ims_approval_confirm_linkage（05 の決裁完了）… 同じく提出済みなら決裁させない。そうでなければ記録を書き、
 *   書き換える前の値を '_rollback_snapshot' に残す（5l の取消で元に戻す）。決裁と同じトランザクションの中で動く。
 * ・ims_approval_cancel_linkage（05 の管理者取消・5l-2）… 残業は自分が足した分だけ引き、遅刻・早退はメモから自分の行だけ消す。
 *   提出済みの月度、または決裁のあとで残業の記録が減っている（食い違う）ときは取り消させない。
 * ・承認待ちの詳細画面 … review_notes() で、提出済みの月度にあたることを注意として出す。
 * 決裁前の申請がある月度は勤怠を提出させない判定は PaidLeaveGuard::filter_monthly_submit() がまとめて行う。
 */
final class AttendanceRecordLinkage
{
    private const TYPES = [ApprovalTypeCatalog::OVERTIME, ApprovalTypeCatalog::LATE_EARLY];

    public static function init(): void
    {
        add_filter('ims_approval_submit_check', [self::class, 'filter_approval_submit'], 10, 4);
        add_filter('ims_approval_confirm_linkage', [self::class, 'filter_confirm_linkage'], 10, 2);
        add_filter('ims_approval_cancel_linkage', [self::class, 'filter_cancel_linkage'], 10, 2);
    }

    /**
     * @param mixed                 $result
     * @param array<string, string> $meta 入力チェック済みの入力
     * @return mixed|\WP_Error
     */
    public static function filter_approval_submit($result, int $user_id, string $form_key, array $meta)
    {
        if (is_wp_error($result) || !in_array($form_key, self::TYPES, true)) {
            return $result;
        }
        $message = AttendanceRecordCalculator::locked_month_message(self::locked_month($user_id, (string) ($meta['target_date'] ?? '')));
        return $message === null
            ? $result
            : new \WP_Error('validation', '入力内容を確認してください。', ['errors' => ['target_date' => $message]]);
    }

    /**
     * @param true|\WP_Error       $result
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
        $type_code = $row !== null ? (string) $row['type_code'] : '';
        if (!in_array($type_code, self::TYPES, true)) {
            return true;
        }

        $user_id = (int) $approval['user_id'];
        $input   = ApprovalRepository::input_meta($id);
        $date    = (string) ($input['target_date'] ?? '');
        if (PaidLeaveCheck::dates_between($date, $date) === []) {
            return new \WP_Error('linkage_failed', '申請内容（対象日）が読み取れないため、勤怠に記録できません。管理者に連絡してください。');
        }

        $locked = AttendanceRecordCalculator::locked_month_message(self::locked_month($user_id, $date));
        if ($locked !== null) {
            return new \WP_Error('linkage_blocked', (string) PaidLeaveCheck::confirm_block_message([$locked]));
        }

        $previous = DailyAttendanceRepository::find($user_id, $date);
        $added    = null;
        if ($type_code === ApprovalTypeCatalog::OVERTIME) {
            $added = AttendanceRecordCalculator::overtime_minutes((string) ($input['overtime_start_time'] ?? ''), (string) ($input['overtime_end_time'] ?? ''));
            if ($added === null) {
                return new \WP_Error('linkage_failed', '申請内容（予定時刻）が読み取れないため、勤怠に記録できません。管理者に連絡してください。');
            }
            $fields = AttendanceRecordCalculator::add_overtime($previous, $added);
        } else {
            $line   = AttendanceRecordCalculator::late_early_line($id, (string) ($input['late_early_type'] ?? ''), (string) ($input['expected_time'] ?? ''));
            $fields = ['note' => AttendanceRecordCalculator::append_note($previous['note'] ?? null, $id, $line)];
        }

        $scheduled = (int) round(UserRepository::get_scheduled_work_hours($user_id) * 60);
        if (!DailyAttendanceRepository::save_approval_fields($user_id, $date, $scheduled, $fields)
            || !ApprovalRepository::save_rollback_snapshot($id, AttendanceRecordCalculator::rollback_snapshot($type_code, $date, $previous, $fields, $added))) {
            return new \WP_Error('linkage_failed', '決裁に伴う処理に失敗したため、承認を取り消しました。管理者に連絡してください。');
        }
        return true;
    }

    /**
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
        $type     = is_array($snapshot) ? (string) ($snapshot['type'] ?? '') : '';
        if (!in_array($type, self::TYPES, true)) {
            return true;
        }
        $user_id = (int) $approval['user_id'];
        $date    = (string) ($snapshot['date'] ?? '');

        $locked = self::locked_month($user_id, $date);
        if ($locked !== null) {
            return new \WP_Error('linkage_blocked', (string) PaidLeaveCheck::cancel_block_message([(string) PaidLeaveCheck::cancel_locked_message([$locked])]));
        }

        $current = DailyAttendanceRepository::find($user_id, $date);
        if ($type === ApprovalTypeCatalog::OVERTIME) {
            $fields = AttendanceRecordCalculator::subtract_overtime($current, (int) ($snapshot['added_minutes'] ?? 0));
            if ($fields === null) {
                return new \WP_Error('linkage_blocked', (string) PaidLeaveCheck::cancel_block_message([
                    '決裁のあとで ' . PaidLeaveCheck::date_label($date) . ' の残業の記録が書き換えられています。勤怠を確認してから取り消してください。',
                ]));
            }
        } else {
            if ($current === null) {
                return true; // 行が無ければ消すメモも無い
            }
            $fields = ['note' => AttendanceRecordCalculator::remove_note($current['note'] ?? null, $id)];
        }

        $scheduled = (int) round(UserRepository::get_scheduled_work_hours($user_id) * 60);
        if (!DailyAttendanceRepository::save_approval_fields($user_id, $date, $scheduled, $fields)) {
            return new \WP_Error('linkage_failed', '勤怠を元に戻す処理に失敗したため、取消をやめました。管理者に連絡してください。');
        }
        return true;
    }

    /**
     * 承認待ちの詳細画面に出す注意（残業・遅刻早退だけ）。
     *
     * @param array<string, string> $input
     * @return array<int, string>
     */
    public static function review_notes(int $applicant_id, string $form_key, array $input): array
    {
        if (!in_array($form_key, self::TYPES, true)) {
            return [];
        }
        $message = AttendanceRecordCalculator::locked_month_message(self::locked_month($applicant_id, (string) ($input['target_date'] ?? '')));
        return $message === null ? [] : [$message];
    }

    /** 対象日の月度の勤怠が提出済み（以降）ならその年月、そうでなければ（日付が不正でも）null。 */
    private static function locked_month(int $user_id, string $date): ?string
    {
        if (PaidLeaveCheck::dates_between($date, $date) === []) {
            return null;
        }
        $ym = SalaryCycleSettings::year_month_for_date($date);
        return MonthlySummaryService::is_editable($user_id, $ym) ? null : $ym;
    }
}
