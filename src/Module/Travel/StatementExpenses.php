<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\BusinessRepository;
use IMS\Module\Attendance\SalaryCycleSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 03 の集計表タブへ、交通費・車両借り上げの事業別内訳を渡す（フィルタ `ims_monthly_statement_expenses`。4i）。
 *
 * 03 は 04 を知らず、このフィルタが返す配列だけを表示する。権限の確認は画面側（本人の画面・管理者の確認画面）が行う。
 * 通勤の交通費と車両借り上げは、会計上の性質が違うため別々に集計して返す（04 §1）。
 */
final class StatementExpenses
{
    /**
     * @param mixed $value 他モジュールの結果（使わない）
     * @return array{commute: array<string, mixed>, vehicle: array<string, mixed>}
     */
    public static function filter($value, int $user_id, string $year_month): array
    {
        $period = SalaryCycleSettings::period_for_year_month($year_month);

        $businesses = [];
        foreach (BusinessRepository::all(true) as $b) {
            $businesses[(int) $b['business_id']] = ['id' => (int) $b['business_id'], 'name' => (string) $b['business_name'], 'color' => (string) $b['color_code']];
        }

        return [
            'commute' => StatementExpensesCalculator::by_business(array_values(ExpenseRepository::commutes_in_range($user_id, $period['start'], $period['end'])), $businesses),
            'vehicle' => StatementExpensesCalculator::by_business(ExpenseRepository::vehicles_in_range($user_id, $period['start'], $period['end']), $businesses),
        ];
    }
}
