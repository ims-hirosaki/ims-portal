<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

use IMS\Module\Attendance\Schema as AttendanceSchema;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の取得のもとになる 03 の勤怠の行を読む（09 §4.2。読むだけ）。
 */
final class LeaveUsageRepository
{
    private const FLAGS = ['paid_leave', 'half_day_am', 'half_day_pm', 'hourly_leave'];

    /**
     * 複数の社員の、有給系の勤怠フラグが付いた日。社員ID => 行（work_date・attendance_flag・hourly_leave_minutes）。
     *
     * @param array<int, int> $user_ids
     * @param string          $start_date 管理を始めた日（'' なら絞らない）
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function rows_for_users(array $user_ids, string $start_date): array
    {
        global $wpdb;
        $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
        $out = array_fill_keys($user_ids, []);
        if ($user_ids === []) {
            return $out;
        }
        $table = AttendanceSchema::daily_attendance_table();
        $in    = implode(',', array_fill(0, count($user_ids), '%d'));
        $flags = implode(',', array_fill(0, count(self::FLAGS), '%s'));
        $args  = array_merge($user_ids, self::FLAGS, [$start_date === '' ? '1000-01-01' : $start_date]);
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, work_date, attendance_flag, hourly_leave_minutes FROM {$table}
                 WHERE user_id IN ({$in}) AND attendance_flag IN ({$flags}) AND work_date >= %s
                 ORDER BY work_date ASC",
                $args
            ),
            ARRAY_A
        );
        foreach ((array) $rows as $r) {
            $out[(int) $r['user_id']][] = $r;
        }
        return $out;
    }
}
