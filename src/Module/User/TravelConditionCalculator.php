<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員ごとの交通費単価・通勤片道距離を「いつから使うか」の判定（01 §3.4。修正管理表 A12）。純粋関数。
 *
 * 変更は1件ずつ履歴に足す（unit_price・one_way_km・apply_from）。ある日に使う値は、
 * 「使い始める日」がその日以前の履歴のうち、いちばん後に登録したもの。
 */
final class TravelConditionCalculator
{
    /** 「はじめから」を表す日。履歴を持つ前の値や、初めての登録に使う。 */
    public const BEGINNING = '2000-01-01';

    /**
     * 勤務日 $date に使う単価・距離。履歴が1件も無い社員は、いまの値 $current を使う。
     *
     * @param array<int, array<string, mixed>> $rows id・unit_price・one_way_km・apply_from（順不同）
     * @param array{unit_price:float, one_way_km:float} $current
     * @return array{unit_price:float, one_way_km:float}
     */
    public static function for_date(array $rows, array $current, string $date): array
    {
        if ($rows === []) {
            return $current;
        }
        $best = null;
        foreach ($rows as $row) {
            if ((string) $row['apply_from'] <= $date && ($best === null || (int) $row['id'] > (int) $best['id'])) {
                $best = $row;
            }
        }
        return ['unit_price' => (float) ($best['unit_price'] ?? 0), 'one_way_km' => (float) ($best['one_way_km'] ?? 0)];
    }

    /**
     * 今回の変更を使い始める日。入力があればその日。空欄なら今日。
     * ただし、通勤距離を初めて登録するとき（それまで0）は、入社してからの分が作られるよう「はじめから」にする。
     */
    public static function apply_from(string $input, float $old_km, float $new_km, string $today): string
    {
        if ($input !== '') {
            return $input;
        }
        return $old_km <= 0 && $new_km > 0 ? self::BEGINNING : $today;
    }
}
