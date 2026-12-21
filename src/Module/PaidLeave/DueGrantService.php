<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

use IMS\Module\User\EmployeeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 付与の確認（09 §5.3）の対象を、社員情報と付与の記録から集める。判定は DueGrantCalculator。
 * 退職処理済みの人とポータルを使えないアカウントは見ない。
 */
final class DueGrantService
{
    /**
     * @return array{rows: array<int, array{key:string, user:\WP_User, code:string, org:string, entry:array<string,mixed>}>, no_hire: array<int, \WP_User>}
     *         rows は付与日・社員番号の順。key は「社員ID|付与日」。
     */
    public static function collect(string $today): array
    {
        $settings = PaidLeaveSettings::get();
        $users    = array_values(array_filter(
            EmployeeRepository::list_employees(false),
            static fn(\WP_User $u): bool => user_can($u, 'ims_use_portal')
        ));
        $grants   = GrantRepository::for_users(array_map(static fn(\WP_User $u): int => (int) $u->ID, $users));

        $rows    = [];
        $no_hire = [];
        foreach ($users as $u) {
            $uid   = (int) $u->ID;
            $terms = PaidLeaveStatusService::terms($uid);
            if ($terms['hire_date'] === '') {
                $no_hire[] = $u;
                continue;
            }
            $daily = (float) get_user_meta($uid, 'scheduled_work_hours', true) ?: 8.0;
            foreach (DueGrantCalculator::due($terms, $daily, $settings, $grants[$uid] ?? [], $today) as $entry) {
                $rows[] = [
                    'key'   => $uid . '|' . $entry['date'],
                    'user'  => $u,
                    'code'  => (string) get_user_meta($uid, 'employee_code', true),
                    'org'   => EmployeeRepository::org_label($uid),
                    'entry' => $entry,
                ];
            }
        }
        usort($rows, static fn(array $a, array $b): int => [$a['entry']['date'], $a['code'], $a['user']->ID] <=> [$b['entry']['date'], $b['code'], $b['user']->ID]);
        return ['rows' => $rows, 'no_hire' => $no_hire];
    }
}
