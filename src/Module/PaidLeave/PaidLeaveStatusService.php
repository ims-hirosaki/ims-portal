<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員の有給の状況を DB と社員情報から集めて、EmployeeLeaveStatus で計算する（一覧・詳細・CSV・印刷の共通の入口）。
 */
final class PaidLeaveStatusService
{
    /**
     * @param array<int, \WP_User> $users
     * @return array<int, array<string, mixed>> 社員ID => EmployeeLeaveStatus::build() の結果に grants・terms を足したもの
     */
    public static function for_users(array $users, string $today): array
    {
        $settings = PaidLeaveSettings::get();
        $ids      = array_map(static fn(\WP_User $u): int => (int) $u->ID, $users);
        $grants   = GrantRepository::for_users($ids);
        $rows     = LeaveUsageRepository::rows_for_users($ids, (string) $settings['start_date']);

        $out = [];
        foreach ($ids as $uid) {
            $terms   = self::terms($uid);
            $status  = EmployeeLeaveStatus::build(
                $grants[$uid] ?? [],
                $rows[$uid] ?? [],
                $settings,
                $today,
                (int) round(((float) get_user_meta($uid, 'scheduled_work_hours', true) ?: 8.0) * 60),
                $terms['end_date']
            );
            $status['grants'] = $grants[$uid] ?? [];
            $status['terms']  = $terms;
            $out[$uid] = $status;
        }
        return $out;
    }

    /**
     * 有給の計算に使う社員情報（01 §3.3。09 §3.2）。
     *
     * @return array{hire_date:string, weekly_work_days:string, annual_work_days:string, end_date:string}
     */
    public static function terms(int $user_id): array
    {
        $retirement = (string) get_user_meta($user_id, 'retirement_date', true);
        if ($retirement === '' && (string) get_user_meta($user_id, 'employment_status', true) === '退職') {
            $retirement = substr((string) get_user_meta($user_id, 'retired_at', true), 0, 10);
        }
        return [
            'hire_date'        => (string) get_user_meta($user_id, 'hire_date', true),
            'weekly_work_days' => (string) get_user_meta($user_id, 'weekly_work_days', true),
            'annual_work_days' => (string) get_user_meta($user_id, 'annual_work_days', true),
            'end_date'         => $retirement,
        ];
    }
}
