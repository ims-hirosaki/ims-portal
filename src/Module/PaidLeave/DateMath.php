<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の計算で使う日付の足し算（純粋関数。Y-m-d の文字列だけを扱う）。
 *
 * 月を足して同じ日が無いときは、その月の末日にする（09 §3.1：8月31日入社の6か月後は2月末日）。
 */
final class DateMath
{
    public static function add_months(string $date, int $months): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        $index = $y * 12 + ($m - 1) + $months;
        $ny    = intdiv($index, 12);
        $nm    = $index % 12 + 1;
        $last  = (int) date('t', (int) mktime(0, 0, 0, $nm, 1, $ny));
        return sprintf('%04d-%02d-%02d', $ny, $nm, min($d, $last));
    }

    public static function add_years(string $date, int $years): string
    {
        return self::add_months($date, $years * 12);
    }

    public static function add_days(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date . ' 00:00:00', new \DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** 付与日から1年の期間の最後の日（翌年の同じ日の前日）。 */
    public static function year_end(string $start): string
    {
        return self::add_days(self::add_years($start, 1), -1);
    }

    /**
     * $start から $end_exclusive までの月数。1か月に満たない端数は1か月に切り上げる。
     * 例：2027-01-01 〜 2028-04-01 は 15、2027-04-02 〜 2029-04-01 は 24。
     */
    public static function months_ceil(string $start, string $end_exclusive): int
    {
        $months = 0;
        while (self::add_months($start, $months) < $end_exclusive) {
            $months++;
        }
        return $months;
    }
}
