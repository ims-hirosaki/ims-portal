<?php

declare(strict_types=1);

namespace IMS\Module\User;

use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員ごとの交通費単価・通勤片道距離の保存と履歴（01 §3.4・§4.7。修正管理表 A12）。
 *
 * いまの値は今までどおりユーザーメタ（travel_unit_price・commute_one_way_km）に持ち、変更のたびに履歴へ1行足す。
 * 履歴は更新・削除しない。保存したら ims_user_travel_condition_changed を出し、04（交通費）が明細を計算し直す。
 */
final class TravelConditionRepository
{
    /** do_action(HOOK, int $user_id, string $apply_from) */
    public const HOOK = 'ims_user_travel_condition_changed';

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'ims_travel_condition_history';
    }

    /** @return array{unit_price:float, one_way_km:float} 勤務日 $date に使う単価・距離 */
    public static function for_date(int $user_id, string $date): array
    {
        return TravelConditionCalculator::for_date(self::rows($user_id), self::current($user_id), $date);
    }

    /** @return array{unit_price:float, one_way_km:float} いま登録されている値 */
    public static function current(int $user_id): array
    {
        return ['unit_price' => UserRepository::get_travel_unit_price($user_id), 'one_way_km' => UserRepository::get_commute_one_way_km($user_id)];
    }

    /**
     * 履歴（新しい順）。テーブルがまだ無いとき（更新の適用前）は空＝いまの値を使う。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rows(int $user_id): array
    {
        global $wpdb;
        if (!self::table_exists()) {
            return [];
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, unit_price, one_way_km, apply_from, created_by, created_at FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC',
            $user_id
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    /**
     * 単価・距離を保存する。値が変わったとき（または使い始める日が指定されたとき）だけ履歴に足す。
     *
     * @param float|null $unit_price null なら変えない（社員CSVの空欄）
     * @param float|null $one_way_km null なら変えない
     * @param string     $from_input 使い始める日（'Y-m-d'）。空文字なら TravelConditionCalculator::apply_from() の決まり
     */
    public static function save(int $user_id, ?float $unit_price, ?float $one_way_km, string $from_input, int $operator_id): void
    {
        $old = self::current($user_id);
        $new = [
            'unit_price' => round($unit_price ?? $old['unit_price'], 2),
            'one_way_km' => round($one_way_km ?? $old['one_way_km'], 2),
        ];
        if (!CompensationHistoryCalculator::is_valid_date($from_input)) {
            $from_input = '';
        }
        $changed = abs($new['unit_price'] - $old['unit_price']) >= 0.005 || abs($new['one_way_km'] - $old['one_way_km']) >= 0.005;
        $append  = ($changed || $from_input !== '') && self::table_exists();
        $from    = TravelConditionCalculator::apply_from($from_input, $old['one_way_km'], $new['one_way_km'], current_time('Y-m-d'));

        if ($append) {
            if (self::rows($user_id) === []) {
                self::append($user_id, $old, TravelConditionCalculator::BEGINNING, $operator_id); // 変更前の日に使う、これまでの値
            }
            self::append($user_id, $new, $from, $operator_id);
        }
        update_user_meta($user_id, 'travel_unit_price', number_format($new['unit_price'], 2, '.', ''));
        update_user_meta($user_id, 'commute_one_way_km', number_format($new['one_way_km'], 2, '.', ''));

        if ($append) {
            do_action(self::HOOK, $user_id, $from);
        }
    }

    /** @param array{unit_price:float, one_way_km:float} $values */
    private static function append(int $user_id, array $values, string $apply_from, int $operator_id): void
    {
        global $wpdb;
        $wpdb->insert(self::table(), [
            'user_id'    => $user_id,
            'unit_price' => number_format($values['unit_price'], 2, '.', ''),
            'one_way_km' => number_format($values['one_way_km'], 2, '.', ''),
            'apply_from' => $apply_from,
            'created_by' => $operator_id,
            'created_at' => current_time('mysql'),
        ]);
    }

    private static function table_exists(): bool
    {
        global $wpdb;
        static $exists = false;
        if (!$exists) {
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', self::table())) === self::table();
        }
        return $exists;
    }
}
