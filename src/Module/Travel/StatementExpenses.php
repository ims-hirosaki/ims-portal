<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\BusinessRepository;
use IMS\Module\Attendance\MonthlySummaryCalculator;
use IMS\Module\Attendance\MonthlySummaryRepository;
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
     * 確定済み（confirmed）で、最終承認のときのスナップショット（4s）があればそれを返す（確定後は固定された値を見せる）。
     * 確定前、またはスナップショットが無い・壊れているときは、実データから計算する。
     *
     * @param mixed $value 他モジュールの結果（使わない）
     * @return array{commute: array<string, mixed>, vehicle: array<string, mixed>}
     */
    public static function filter($value, int $user_id, string $year_month): array
    {
        $summary = MonthlySummaryRepository::find($user_id, $year_month);
        if ($summary !== null && (string) $summary['status'] === MonthlySummaryCalculator::CONFIRMED) {
            $snapshot = StatementExpensesCalculator::decode_snapshot(isset($summary['snapshot_travel']) ? (string) $summary['snapshot_travel'] : null);
            if ($snapshot !== null) {
                return $snapshot;
            }
        }
        return self::live($user_id, $year_month);
    }

    /**
     * 最終承認のときに、事業別集計のスナップショットを作る（フィルタ `ims_monthly_summary_final_snapshot`。4s）。
     *
     * @param mixed $value 他モジュールの結果（使わない）
     * @return string wp_monthly_summary.snapshot_travel に保存するJSON
     */
    public static function snapshot_filter($value, int $user_id, string $year_month): string
    {
        return StatementExpensesCalculator::encode_snapshot(self::live($user_id, $year_month));
    }

    /**
     * 実データ（通勤・車両借り上げの明細）から事業別に集計する。
     *
     * @return array{commute: array<string, mixed>, vehicle: array<string, mixed>}
     */
    public static function live(int $user_id, string $year_month): array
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
