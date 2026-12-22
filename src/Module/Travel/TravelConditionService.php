<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\MonthlySummaryService;
use IMS\Module\Attendance\SalaryCycleSettings;
use IMS\Module\User\TravelConditionRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員ごとの単価・通勤距離（01）を、勤務日ごとに決めて明細に使う（04 §2.3。修正管理表 A12）。
 */
final class TravelConditionService
{
    /** 勤務日 $date の明細に使う単価（社員個別 → その日の月度の組織共通単価 → 0円）。 */
    public static function unit_price(int $user_id, string $date): string
    {
        $common = GasolinePriceService::price_for_date($date);
        $price  = CommutePlanner::resolve_unit_price(TravelConditionRepository::for_date($user_id, $date)['unit_price'], $common);
        if ($price === '0.00') {
            // その日に使える単価がどこにも無い（単価を登録する前の日）。0円で固まらないよう、いまの個別単価を使う
            $price = CommutePlanner::resolve_unit_price(TravelConditionRepository::current($user_id)['unit_price'], null);
        }
        return $price;
    }

    /** 勤務日 $date の通勤片道距離（km）。 */
    public static function one_way_km(int $user_id, string $date): float
    {
        return TravelConditionRepository::for_date($user_id, $date)['one_way_km'];
    }

    /** 01 の ims_user_travel_condition_changed から呼ぶ入口。社員の保存を妨げないよう、例外は記録だけする。 */
    public static function on_changed(int $user_id, string $apply_from): void
    {
        try {
            self::recalculate($user_id, $apply_from);
        } catch (\Throwable $e) {
            error_log('[IMS Portal] 単価・通勤距離の変更後の交通費の計算し直しに失敗しました（社員ID ' . $user_id . '）：' . $e->getMessage());
        }
    }

    /**
     * 使い始める日以降の明細を計算し直す。提出済み・確定済みの月は変えない。
     * 使い始める日より前は変えないが、単価が無くて0円のままの明細だけは単価を入れ直す。
     *
     * @return int 直した明細の件数
     */
    public static function recalculate(int $user_id, string $apply_from): int
    {
        global $wpdb;
        $dates = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT work_date FROM ' . Schema::expenses_table() . ' WHERE user_id = %d AND (work_date >= %s OR unit_price = 0) ORDER BY work_date',
            $user_id,
            $apply_from
        )) ?: [];

        $count    = 0;
        $editable = [];
        foreach ($dates as $date) {
            $date  = (string) $date;
            $month = SalaryCycleSettings::year_month_for_date($date);
            $editable[$month] ??= MonthlySummaryService::is_editable($user_id, $month);
            if ($editable[$month]) {
                // 通勤の自動生成・本人の変更と重ならないよう、1日ずつ順番に行う（5ab-2 と同じ）
                $done = CommuteDayLock::run($user_id, $date, static fn (): int => self::recalculate_day($user_id, $date, $date >= $apply_from), null);
                if ($done === null) {
                    error_log("[IMS Portal] 交通費の計算し直しができなかった日があります（社員ID {$user_id}・{$date}）");
                }
                $count += (int) $done;
            }
        }
        return $count;
    }

    private static function recalculate_day(int $user_id, string $date, bool $with_distance): int
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, expense_type, commute_type, distance_km, is_round_trip, unit_price, is_zero_suppressed FROM '
            . Schema::expenses_table() . ' WHERE user_id = %d AND work_date = %s',
            $user_id,
            $date
        ), ARRAY_A) ?: [];

        $price = self::unit_price($user_id, $date);
        $km    = $with_distance ? self::one_way_km($user_id, $date) : null;
        $count = 0;
        foreach ($rows as $row) {
            if (!$with_distance && (float) $row['unit_price'] > 0) {
                continue; // 使い始める日より前の、単価の入っている明細は変えない
            }
            $update = TravelConditionPlanner::update_for($row, $price, $km, CalcSettings::rounding_mode());
            if ($update !== null && ExpenseRepository::update((int) $row['id'], $user_id, $update)) {
                $count++;
            }
        }
        return $count;
    }
}
