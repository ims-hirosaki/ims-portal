<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 付与日数（労働基準法 第39条。09 §2.1）。純粋関数。
 *
 * 比例付与：週の所定労働時間が30時間未満で、週の所定労働日数が4日以下（または年間の所定労働日数が216日以下）の人。
 * ・週の所定労働時間は 1日の所定労働時間 × 週の所定労働日数（09 §3.2・§9 #8）。
 * ・年間の所定労働日数が入っている人は、それを優先し、週30時間未満として扱う（09 §3.2）。
 */
final class GrantDaysCalculator
{
    /** 通常の付与日数（段階 0〜6） */
    private const NORMAL = [10, 11, 12, 14, 16, 18, 20];

    /** 比例付与の日数（週の所定労働日数 => 段階 0〜6） */
    private const PROPORTIONAL = [
        4 => [7, 8, 9, 10, 12, 13, 15],
        3 => [5, 6, 6, 8, 9, 10, 11],
        2 => [3, 4, 4, 5, 6, 6, 7],
        1 => [1, 2, 2, 2, 3, 3, 3],
    ];

    /**
     * @param int      $stage           段階（0 = 0.5年 … 6 = 6.5年以上。GrantScheduleCalculator が出す）
     * @param int|null $weekly_days     週の所定労働日数（1〜7。未登録は null）
     * @param int|null $annual_days     年間の所定労働日数（未登録は null）。入っていれば優先する
     * @param float    $daily_hours     1日の所定労働時間（時間）
     * @return array{days:int, proportional:bool, weekly_days_row:int|null, weekly_hours:float|null}|null
     *         日数を決められない（週・年間の日数がどちらも無い）ときは null。
     *         weekly_days_row は比例付与の表の行（週の日数。年間の日数から決めたときもその行）。0 は年間48日未満で付与なし。
     */
    public static function days(int $stage, ?int $weekly_days, ?int $annual_days, float $daily_hours): ?array
    {
        $stage = max(0, min(GrantScheduleCalculator::MAX_STAGE, $stage));

        if ($annual_days !== null && $annual_days > 0) {
            $row = self::row_from_annual_days($annual_days);
            if ($row === null) {
                return ['days' => self::NORMAL[$stage], 'proportional' => false, 'weekly_days_row' => null, 'weekly_hours' => null];
            }
            return ['days' => $row === 0 ? 0 : self::PROPORTIONAL[$row][$stage], 'proportional' => true, 'weekly_days_row' => $row, 'weekly_hours' => null];
        }

        if ($weekly_days === null || $weekly_days <= 0) {
            return null;
        }
        $weekly_hours = round($daily_hours * $weekly_days, 2);
        if ($weekly_days >= 5 || $weekly_hours >= 30.0) {
            return ['days' => self::NORMAL[$stage], 'proportional' => false, 'weekly_days_row' => null, 'weekly_hours' => $weekly_hours];
        }
        return ['days' => self::PROPORTIONAL[$weekly_days][$stage], 'proportional' => true, 'weekly_days_row' => $weekly_days, 'weekly_hours' => $weekly_hours];
    }

    /** 年間の所定労働日数から比例付与の行（週の日数）。217日以上は比例付与ではない（null）。48日未満は 0（付与なし）。 */
    private static function row_from_annual_days(int $annual_days): ?int
    {
        if ($annual_days >= 217) {
            return null;
        }
        if ($annual_days >= 169) {
            return 4;
        }
        if ($annual_days >= 121) {
            return 3;
        }
        if ($annual_days >= 73) {
            return 2;
        }
        return $annual_days >= 48 ? 1 : 0;
    }
}
