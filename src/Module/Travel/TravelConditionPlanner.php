<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

/**
 * 社員ごとの単価・通勤距離が変わったときの、明細1件の計算し直し（04 §2.3。修正管理表 A12）。DB/WPに触れない純粋関数。
 */
final class TravelConditionPlanner
{
    /**
     * 更新する内容。単価も距離も変わらなければ null（ほかの設定が変わっていても、ここでは金額を動かさない）。
     *
     * @param array<string, mixed> $row expense_type・commute_type・distance_km・is_round_trip・unit_price・is_zero_suppressed
     * @param float|null $one_way_km 通勤の片道距離。null なら距離は変えない（車両借り上げは常に本人の入力のまま）
     * @return array<string, mixed>|null
     */
    public static function update_for(array $row, string $unit_price, ?float $one_way_km, string $mode): ?array
    {
        $is_commute = $row['expense_type'] === 'commute';
        $distance   = $is_commute && $one_way_km !== null ? round($one_way_km * 2, 2) : (float) $row['distance_km'];

        if (abs($distance - (float) $row['distance_km']) < 0.005 && abs((float) $unit_price - (float) $row['unit_price']) < 0.005) {
            return null;
        }
        if ((int) $row['is_zero_suppressed'] === 1) {
            $amount = 0; // 有給日などの0円処理は0円のまま（通常の日に戻ったときのために、単価・距離だけ直す）
        } elseif ($is_commute) {
            $amount = ExpenseCalculator::commute_amount($distance, (string) $row['commute_type'], (float) $unit_price, $mode);
        } else {
            $amount = ExpenseCalculator::vehicle_amount($distance, (int) $row['is_round_trip'] === 1, (float) $unit_price, $mode);
        }
        return ['distance_km' => number_format($distance, 2, '.', ''), 'unit_price' => $unit_price, 'amount' => $amount];
    }
}
