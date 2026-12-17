<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の決裁完了で通勤交通費を0円にしたことのお知らせ（04 §3.1「有給申請が承認されたため、○月○日の通勤交通費を0円に
 * 変更しました」。5o-3）。純粋関数（DB/WPに触れない）。
 *
 * お知らせはユーザーごとに `[{approval_id, dates:['Y-m-d', …], created_at}]` の形で持つ（新しい順）。
 */
final class PaidLeaveTravelNoticeCalculator
{
    /** 持っておくお知らせの数の上限（古いものから消す）。 */
    public const MAX = 20;

    /** 本文に日付を並べる上限（それより多いときは「ほか N 日」）。 */
    private const DATES_SHOWN = 5;

    /** @param string[] $dates */
    public static function message(array $dates, string $this_year): string
    {
        $dates = self::clean_dates($dates);
        if ($dates === []) {
            return '';
        }
        $shown = array_map(static fn(string $d): string => self::date_label($d, $this_year), array_slice($dates, 0, self::DATES_SHOWN));
        $rest  = count($dates) - count($shown);
        return '有給申請が承認されたため、' . implode('・', $shown) . ($rest > 0 ? "ほか {$rest} 日" : '') . 'の通勤交通費を0円に変更しました。';
    }

    /**
     * お知らせを足す（同じ申請の分があれば日付をまとめて先頭へ）。
     *
     * @param mixed $list 保存値（壊れていてもよい）
     * @param string[] $dates
     * @return array<int, array{approval_id:int, dates:string[], created_at:string}>
     */
    public static function add(mixed $list, int $approval_id, array $dates, string $created_at): array
    {
        $list  = self::normalize($list);
        $dates = self::clean_dates($dates);
        if ($approval_id <= 0 || $dates === []) {
            return $list;
        }
        foreach ($list as $n) {
            if ($n['approval_id'] === $approval_id) {
                $dates = self::clean_dates(array_merge($n['dates'], $dates));
            }
        }
        $list = self::remove($list, $approval_id);
        array_unshift($list, ['approval_id' => $approval_id, 'dates' => $dates, 'created_at' => $created_at]);
        return array_slice($list, 0, self::MAX);
    }

    /**
     * その申請のお知らせを消す（本人が「確認しました」を押したとき・管理者取消で0円が元に戻ったとき）。
     *
     * @param mixed $list 保存値（壊れていてもよい）
     * @return array<int, array{approval_id:int, dates:string[], created_at:string}>
     */
    public static function remove(mixed $list, int $approval_id): array
    {
        return array_values(array_filter(self::normalize($list), static fn(array $n): bool => $n['approval_id'] !== $approval_id));
    }

    /**
     * 保存値を読み直す（壊れた行は捨てる）。
     *
     * @return array<int, array{approval_id:int, dates:string[], created_at:string}>
     */
    public static function normalize(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $n) {
            if (!is_array($n) || (int) ($n['approval_id'] ?? 0) <= 0) {
                continue;
            }
            $dates = self::clean_dates((array) ($n['dates'] ?? []));
            if ($dates === []) {
                continue;
            }
            $out[] = ['approval_id' => (int) $n['approval_id'], 'dates' => $dates, 'created_at' => (string) ($n['created_at'] ?? '')];
        }
        return $out;
    }

    /** @return string[] 正しい日付だけ・重複なし・古い順 */
    private static function clean_dates(array $dates): array
    {
        $ok = array_values(array_unique(array_filter(array_map('strval', $dates), static function (string $d): bool {
            return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        })));
        sort($ok);
        return $ok;
    }

    private static function date_label(string $d, string $this_year): string
    {
        [$y, $m, $day] = explode('-', $d);
        return ($y === $this_year ? '' : $y . '年') . (int) $m . '月' . (int) $day . '日';
    }
}
