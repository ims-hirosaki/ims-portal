<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 月次勤務表で勤怠フラグを変えられない日（§3.2。Phase 5w）。
 *
 * 03 は申請（05）の作りを知らない。05 が `ims_attendance_flag_locks` フィルタで
 * 「決裁済みの有給休暇申請の日 => 理由」を寄与する（05 が無効なら、変えられない日は無い）。
 */
final class AttendanceFlagLocks
{
    /**
     * @return array<string, string> 'Y-m-d' => 変えられない理由
     */
    public static function for_range(int $user_id, string $start, string $end): array
    {
        $locks = apply_filters('ims_attendance_flag_locks', [], $user_id, $start, $end);
        if (!is_array($locks)) {
            return [];
        }
        $out = [];
        foreach ($locks as $date => $message) {
            if (is_string($date) && $date >= $start && $date <= $end && is_string($message) && $message !== '') {
                $out[$date] = $message;
            }
        }
        return $out;
    }

    public static function for_date(int $user_id, string $date): ?string
    {
        return self::for_range($user_id, $date, $date)[$date] ?? null;
    }

    /**
     * 有給・半日休・時間休を付けようとしたときに案内する、有給休暇申請の画面の URL。
     * 05 が `ims_attendance_paid_leave_apply_url` フィルタで返す。05 が無効なら空文字（案内だけ出す）。
     */
    public static function apply_url(string $date, string $flag): string
    {
        $url = apply_filters('ims_attendance_paid_leave_apply_url', '', $date, $flag);
        return is_string($url) ? $url : '';
    }
}
