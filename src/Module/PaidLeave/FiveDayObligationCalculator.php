<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 年5日の取得義務の状況（労働基準法 第39条第7項。09 §2.3・§4.4）。純粋関数。
 *
 * ・対象は、10日以上の法定の付与（grant_type = statutory）。移行時の残日数（opening）・会社独自の追加付与（extra）は使わない。
 *   管理を始めた日より前の付与も使わない（その前の取得が分からないため）。
 * ・付与日から1年以内の取得を数える（全日 1、半日 0.5。時間休は数えない）。
 * ・次の付与が1年以内に来て期間が重なるときは、まとめて1つの期間にする（施行規則 第24条の5 の特例。§9 #15）。
 *   取らせる日数 ＝ 期間の月数 ÷ 12 × 5日。月数の1か月未満の端数は1か月に、日数の1日未満の端数は1日に切り上げる。
 */
final class FiveDayObligationCalculator
{
    public const REQUIRED_DAYS = 5;
    private const MIN_GRANT_DAYS = 10;

    /**
     * @param array<int, array<string, mixed>> $grants  付与（grant_type・grant_date・granted_days・voided_at）
     * @param array<int, array<string, mixed>> $usages  取得（LeaveUsage の形）
     * @param string $as_of               基準日
     * @param int    $notice_after_months お知らせを出す時期（付与日から○か月後。設定）
     * @param string $start_date          管理を始めた日（'' なら絞らない）
     * @return array{periods: array<int, array<string, mixed>>, current: array<string, mixed>|null}
     */
    public static function evaluate(array $grants, array $usages, string $as_of, int $notice_after_months, string $start_date = ''): array
    {
        $dates = [];
        foreach ($grants as $g) {
            if (!empty($g['voided_at']) || ($g['grant_type'] ?? '') !== 'statutory' || (float) ($g['granted_days'] ?? 0) < self::MIN_GRANT_DAYS) {
                continue;
            }
            $date = (string) $g['grant_date'];
            if ($start_date !== '' && $date < $start_date) {
                continue;
            }
            $dates[$date] = true;
        }
        $dates = array_keys($dates);
        sort($dates);

        $periods = [];
        $i = 0;
        while ($i < count($dates)) {
            $start  = $dates[$i];
            $end    = DateMath::year_end($start);
            $merged = [$start];
            while ($i + 1 < count($dates) && $dates[$i + 1] <= $end) { // 期間が重なる
                $i++;
                $merged[] = $dates[$i];
                $end = DateMath::year_end($dates[$i]);
            }
            $i++;
            $required = count($merged) === 1
                ? (float) self::REQUIRED_DAYS
                : (float) self::required_for_merged($start, $end);
            $periods[] = self::period($start, $end, $merged, $required, $usages, $as_of, $notice_after_months);
        }

        $current = null;
        foreach ($periods as $p) {
            if ($p['start'] <= $as_of && $as_of <= $p['end']) {
                $current = $p;
            }
        }
        return ['periods' => $periods, 'current' => $current];
    }

    /** 重なった期間で取らせる日数（月数 ÷ 12 × 5日。月・日とも端数は切り上げ）。 */
    public static function required_for_merged(string $start, string $end): int
    {
        $months = DateMath::months_ceil($start, DateMath::add_days($end, 1));
        return (int) ceil($months * self::REQUIRED_DAYS / 12);
    }

    /**
     * @param array<int, string> $grant_dates
     * @return array<string, mixed>
     */
    private static function period(string $start, string $end, array $grant_dates, float $required, array $usages, string $as_of, int $notice_after_months): array
    {
        $taken = 0.0;
        foreach ($usages as $u) {
            $date = (string) ($u['date'] ?? '');
            if ($date >= $start && $date <= $end && $date <= $as_of) {
                $taken += LeaveUsage::days_for_five_day_rule($u);
            }
        }
        $shortfall   = max(0.0, $required - $taken);
        $notice_from = DateMath::add_months($start, max(1, $notice_after_months));
        return [
            'start'       => $start,
            'end'         => $end,
            'grant_dates' => $grant_dates,
            'merged'      => count($grant_dates) > 1,
            'required'    => $required,
            'taken'       => $taken,
            'shortfall'   => $shortfall,
            'notice_from' => $notice_from,
            'notice_due'  => $shortfall > 0 && $as_of >= $notice_from && $as_of <= $end,
            'overdue'     => $shortfall > 0 && $as_of > $end,
            'met'         => $shortfall <= 0,
        ];
    }
}
