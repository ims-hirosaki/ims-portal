<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 入社日と有給の設定から、付与日の並びと各回の段階（勤続年数の区分）を出す（09 §3.1・§4）。純粋関数。
 *
 * 段階（stage）は §2.1 の表の列：0 = 0.5年、1 = 1.5年 … 6 = 6.5年以上。
 *
 * ・入社日ごと：入社6か月後に初回（段階0）、以後は初回の付与日から1年ごと。
 * ・全員そろえる：初回は入社6か月後（段階0）。2回目は初回のあとに来る最初の「そろえる日」に前倒しで付与し（段階1）、
 *   以後は毎年そろえる日。初回の付与日がちょうどそろえる日なら、2回目は翌年のそろえる日。
 */
final class GrantScheduleCalculator
{
    public const MAX_STAGE = 6;

    /**
     * 付与日の並び（$until まで。$until の日を含む）。
     *
     * @param array{grant_mode:string,uniform_month:int,uniform_day:int} $settings PaidLeaveSettings::get() の値
     * @return array<int, array{date:string, stage:int}>
     */
    public static function schedule(string $hire_date, array $settings, string $until): array
    {
        $first = DateMath::add_months($hire_date, 6);
        $list  = [];
        if ($first > $until) {
            return $list;
        }
        $list[] = ['date' => $first, 'stage' => 0];

        if (($settings['grant_mode'] ?? '') === PaidLeaveSettings::MODE_HIRE_DATE) {
            for ($n = 1; ($date = DateMath::add_years($first, $n)) <= $until; $n++) {
                $list[] = ['date' => $date, 'stage' => min($n, self::MAX_STAGE)];
            }
            return $list;
        }

        $date = self::next_uniform_date($first, (int) ($settings['uniform_month'] ?? 4), (int) ($settings['uniform_day'] ?? 1));
        for ($stage = 1; $date <= $until; $stage++) {
            $list[] = ['date' => $date, 'stage' => min($stage, self::MAX_STAGE)];
            $date   = DateMath::add_years($date, 1);
        }
        return $list;
    }

    /**
     * $date 以降（$date の日を含む）で最初の付与。まだ無ければ（10年先まで探して）null。
     *
     * @param array{grant_mode:string,uniform_month:int,uniform_day:int} $settings
     * @return array{date:string, stage:int}|null
     */
    public static function next_on_or_after(string $hire_date, array $settings, string $date): ?array
    {
        foreach (self::schedule($hire_date, $settings, DateMath::add_years($date, 10)) as $grant) {
            if ($grant['date'] >= $date) {
                return $grant;
            }
        }
        return null;
    }

    /** $after より後（同じ日は含まない）で最初の「そろえる日」。 */
    public static function next_uniform_date(string $after, int $month, int $day): string
    {
        $year      = (int) substr($after, 0, 4);
        $candidate = sprintf('%04d-%02d-%02d', $year, $month, $day);
        return $candidate > $after ? $candidate : sprintf('%04d-%02d-%02d', $year + 1, $month, $day);
    }
}
