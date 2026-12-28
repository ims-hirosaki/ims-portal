<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 在宅勤務の区分の保存（03 §3.6）。本人が月次勤務表で日ごとに選ぶ。判定は RemoteWorkCalculator。
 * 提出済み以降の月度は変えられない（勤怠フラグと同じ）。
 */
final class RemoteWorkService
{
    /** @return true|\WP_Error */
    public static function set(int $user_id, string $work_date, string $value)
    {
        [$y, $m, $d] = array_map('intval', array_pad(explode('-', $work_date), 3, '0'));
        if (!checkdate($m, $d, $y)) {
            return new \WP_Error('validation', '日付が正しくありません。');
        }
        if (!MonthlySummaryService::is_editable($user_id, SalaryCycleSettings::year_month_for_date($work_date))) {
            return new \WP_Error('month_locked', 'この月度はすでに提出されているため、編集できません。');
        }

        $daily = DailyAttendanceRepository::find($user_id, $work_date);
        $flag  = $daily !== null ? (string) $daily['attendance_flag'] : AttendanceFlagCalculator::NONE;
        $error = RemoteWorkCalculator::change_error($flag, $value);
        if ($error !== null) {
            return new \WP_Error('validation', $error);
        }

        $old = $daily !== null ? (string) $daily['remote_work'] : RemoteWorkCalculator::NONE;
        if ($old === $value) {
            return true;
        }

        $scheduled_minutes = (int) round(UserRepository::get_scheduled_work_hours($user_id) * 60);
        if (!DailyAttendanceRepository::save_remote_work($user_id, $work_date, $scheduled_minutes, $value)) {
            return new \WP_Error('db_error', '在宅の区分を保存できませんでした。');
        }

        // 04（通勤交通費）が在宅の日の0円処理を同期する受け口。
        do_action('ims_attendance_remote_work_changed', $user_id, $work_date, $old, $value);
        return true;
    }
}
