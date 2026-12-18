<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 月次データスナップショット用に、01_ユーザー管理モジュールの給与テーブルを読む
 * （03_attendance_management.md §3.5・§6.1）。読み取り専用。書き込みは一切しない。
 *
 * 「どの行を採用するか」の判断は SalarySnapshotCalculator（純粋関数）に任せ、
 * ここは対象月末日以前の行をそのまま返すだけにする（取り消した行は除く。01 §3.4・5v-1）。
 */
final class SalarySnapshotRepository
{
    /**
     * 月度 $year_month の給与条件（対象月末日時点で有効な基本給・手当）。
     * 最終承認のスナップショット（MonthlySummaryService::final_approve）と、
     * 最終承認前の集計表の見込み（MonthlyStatementView。4af）の両方がこれを使う（同じ判定を二重に持たない）。
     *
     * @return array{base_salary:?int, allowances_json:string}
     */
    public static function values_for_month(int $user_id, string $year_month): array
    {
        $as_of = SalarySnapshotCalculator::month_end_date($year_month);
        return [
            'base_salary'     => SalarySnapshotCalculator::base_salary(self::salary_rows($user_id, $as_of), $as_of),
            'allowances_json' => SalarySnapshotCalculator::allowances_json(
                SalarySnapshotCalculator::allowances(self::allowance_rows($user_id, $as_of), $as_of)
            ),
        ];
    }

    /**
     * @return array<int, array{id:string, base_salary:string, effective_date:string}>
     */
    public static function salary_rows(int $user_id, string $as_of_date): array
    {
        global $wpdb;
        $t = $wpdb->prefix . 'salary_history';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, base_salary, effective_date FROM {$t} WHERE user_id = %d AND effective_date <= %s AND voided_at IS NULL",
            $user_id,
            $as_of_date
        ), ARRAY_A) ?: [];
    }

    /**
     * @return array<int, array{id:string, allowance_master_id:string, amount:string, effective_date:string}>
     */
    public static function allowance_rows(int $user_id, string $as_of_date): array
    {
        global $wpdb;
        $t = $wpdb->prefix . 'user_allowances';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, allowance_master_id, amount, effective_date FROM {$t} WHERE user_id = %d AND effective_date <= %s AND voided_at IS NULL",
            $user_id,
            $as_of_date
        ), ARRAY_A) ?: [];
    }
}
