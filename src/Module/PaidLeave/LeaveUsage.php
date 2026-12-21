<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の取得を 03 の勤怠の行から作る（09 §4.2）。純粋関数。
 *
 * 取得は別のテーブルに二重持ちせず、wp_daily_attendance の attendance_flag・hourly_leave_minutes から数える。
 * ・paid_leave = 全日、half_day_am / half_day_pm = 半日、hourly_leave = 時間休（分を1時間単位に切り上げ）
 * ・管理を始めた日（設定）より前の日は数えない（移行時の残日数に含まれているため。§9 #9）
 */
final class LeaveUsage
{
    public const FULL   = 'full';
    public const HALF   = 'half';
    public const HOURLY = 'hourly';

    /**
     * @param array<int, array<string, mixed>> $rows       勤怠の行（work_date・attendance_flag・hourly_leave_minutes）
     * @param string                           $start_date 管理を始めた日（'' なら絞らない）
     * @return array<int, array{date:string, kind:string, hours:int}> 日付の古い順。hours は時間休のときだけ 1 以上
     */
    public static function from_attendance_rows(array $rows, string $start_date): array
    {
        $list = [];
        foreach ($rows as $row) {
            $date = (string) ($row['work_date'] ?? '');
            if ($date === '' || ($start_date !== '' && $date < $start_date)) {
                continue;
            }
            switch ((string) ($row['attendance_flag'] ?? '')) {
                case 'paid_leave':
                    $list[] = ['date' => $date, 'kind' => self::FULL, 'hours' => 0];
                    break;
                case 'half_day_am':
                case 'half_day_pm':
                    $list[] = ['date' => $date, 'kind' => self::HALF, 'hours' => 0];
                    break;
                case 'hourly_leave':
                    $hours = (int) ceil(max(0, (int) ($row['hourly_leave_minutes'] ?? 0)) / 60);
                    if ($hours > 0) {
                        $list[] = ['date' => $date, 'kind' => self::HOURLY, 'hours' => $hours];
                    }
                    break;
            }
        }
        usort($list, static fn(array $a, array $b): int => strcmp($a['date'], $b['date']));
        return $list;
    }

    /** 年5日に数える日数（全日 1、半日 0.5、時間休 0。09 §2.3）。 */
    public static function days_for_five_day_rule(array $usage): float
    {
        return match ($usage['kind'] ?? '') {
            self::FULL => 1.0,
            self::HALF => 0.5,
            default    => 0.0,
        };
    }
}
