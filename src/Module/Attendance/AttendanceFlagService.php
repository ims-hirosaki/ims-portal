<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Module\Timecard\Repository as TimecardRepository;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 勤怠フラグの設定を行うサービス（03_attendance_management.md §3.2）。
 *
 * 打刻データ（02）を読む → AttendanceFlagCalculator で最終値を算出する → 保存する、
 * という DailyAttendanceService::recalculate() と同じ流れを「人が明示的にフラグを
 * 指定する」入口として提供する。
 *
 * 3c時点ではこのサービス自体に画面・APIは無い（未接続）。3e（スタッフ向け月次勤務表画面）の
 * 勤怠フラグ・プルダウンから、このメソッドをそのまま呼び出す想定。
 *
 * 3f-4で月次提出後の編集ロック（§4.1「ステータスがsubmitted以降は読み取り専用」）を追加した。
 * MonthlySummaryService::is_editable() で判定する。
 */
final class AttendanceFlagService
{
    /**
     * 指定ユーザー・勤務日の勤怠フラグを設定する。
     *
     * @return true|\WP_Error
     */
    public static function set_flag(int $user_id, string $work_date, string $flag, ?int $hourly_leave_minutes = null)
    {
        return self::apply_flag($user_id, $work_date, $flag, $hourly_leave_minutes, false);
    }

    /**
     * 05 の管理者取消（5l-2）で、決裁完了の前のフラグに戻すときに使う。処理は set_flag() と同じ
     * （事業別時間の自動割り当ての解除・04 の交通費の同期も同じ流れで動く）。
     *
     * 「フラグなし」に戻す日に打刻がまだ揃っていなくても（未来の日など）エラーにせず、労働時間を空（NULL）にして
     * 保存する点は、5u-1 で set_flag() も同じにした（現在は処理に違いは無い。呼び出し元を区別するために残している）。
     *
     * @return true|\WP_Error
     */
    public static function restore_flag(int $user_id, string $work_date, string $flag, ?int $hourly_leave_minutes = null)
    {
        return self::apply_flag($user_id, $work_date, $flag, $hourly_leave_minutes, true);
    }

    /** @return true|\WP_Error */
    private static function apply_flag(int $user_id, string $work_date, string $flag, ?int $hourly_leave_minutes, bool $restoring)
    {
        if (!in_array($flag, AttendanceFlagCalculator::FLAGS, true)) {
            return new \WP_Error('validation', '不正な勤怠フラグです。');
        }

        $year_month = SalaryCycleSettings::year_month_for_date($work_date);
        if (!MonthlySummaryService::is_editable($user_id, $year_month)) {
            return new \WP_Error('month_locked', 'この月度はすでに提出されているため、編集できません。');
        }

        $stored_hourly_minutes = null;
        if ($flag === AttendanceFlagCalculator::HOURLY_LEAVE) {
            if (!is_int($hourly_leave_minutes) || $hourly_leave_minutes <= 0) {
                return new \WP_Error('validation', '時間休の時間数（分）を正しく入力してください。');
            }
            $stored_hourly_minutes = $hourly_leave_minutes;
        }

        $previous  = DailyAttendanceRepository::find($user_id, $work_date);
        $old_flag  = $previous !== null ? (string) $previous['attendance_flag'] : AttendanceFlagCalculator::NONE;

        $scheduled_minutes = (int) round(UserRepository::get_scheduled_work_hours($user_id) * 60);

        // A22：時間休は1時間単位・所定労働時間より短く（HourlyLeaveRule）。管理者取消で元の値に戻すときは、
        // 以前に保存された値をそのまま戻すため確かめない。
        if ($stored_hourly_minutes !== null && !$restoring) {
            $rule_error = HourlyLeaveRule::error($stored_hourly_minutes, $scheduled_minutes);
            if ($rule_error !== null) {
                return new \WP_Error('validation', $rule_error);
            }
        }
        $logs = TimecardRepository::logs_for_date($user_id, $work_date);
        $raw  = WorkTimeCalculator::calculate_day($logs, $work_date, $scheduled_minutes, TimeRoundingSettings::minutes());

        $metrics = AttendanceFlagCalculator::apply($flag, $scheduled_minutes, $raw, $stored_hourly_minutes);
        if ($metrics === null) {
            // 「フラグなし」に戻すときは、打刻が揃っていなくても（打刻の無い日に付けた有給を外す等）エラーにせず、
            // 労働時間を空（NULL）にして保存する。フラグを一度も付けていない日と同じ状態。打刻が揃えば再計算で埋まる。
            // 5u-1：以前はこれを管理者取消（restore_flag）に限っていたため、スタッフが打刻の無い日に付けた
            // 有給などを外せなかった（修正管理表 A11）。
            if ($flag !== AttendanceFlagCalculator::NONE) {
                return new \WP_Error('incomplete', 'この日はまだ退勤打刻が完了していないため、フラグを反映できません。');
            }
            $metrics = ['actual_minutes' => null, 'overtime_legal_min' => null, 'overtime_illegal_min' => null, 'late_night_minutes' => null];
        }

        $saved = DailyAttendanceRepository::save(
            $user_id,
            $work_date,
            $scheduled_minutes,
            $flag,
            $stored_hourly_minutes,
            $metrics,
            $raw['rounded_clock_in_minutes'] ?? null,
            $raw['rounded_clock_out_minutes'] ?? null
        );
        if (!$saved) {
            return new \WP_Error('db_error', '勤怠フラグの保存に失敗しました。');
        }

        // 3q-2：有給日の事業別時間の自動割り当て（有給を外したときは自動割り当ての行を取り除く）。
        if ($old_flag !== $flag) {
            AutoAllocationService::on_flag_changed($user_id, $work_date, $old_flag, $flag);
            // 04（通勤交通費）が有給・振替休の0円処理などを同期する受け口。
            do_action('ims_attendance_flag_changed', $user_id, $work_date, $old_flag, $flag);
        }

        return true;
    }
}
