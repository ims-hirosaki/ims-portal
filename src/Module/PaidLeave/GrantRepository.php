<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

use IMS\Support\DbTransaction;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の付与の記録（wp_ims_paid_leave_grants。09 §7.1）の読み書き。物理削除しない。
 */
final class GrantRepository
{
    public const TYPE_STATUTORY = 'statutory';
    public const TYPE_OPENING   = 'opening';
    public const TYPE_EXTRA     = 'extra';

    /**
     * 社員の付与（取り消したものも含む。付与日の古い順）。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function for_user(int $user_id): array
    {
        global $wpdb;
        $table = Schema::grants_table();
        $rows  = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d ORDER BY grant_date ASC, id ASC", $user_id),
            ARRAY_A
        );
        return is_array($rows) ? $rows : [];
    }

    /**
     * 複数の社員の付与（取り消したものも含む）。社員ID => 付与日の古い順の行。
     *
     * @param array<int, int> $user_ids
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function for_users(array $user_ids): array
    {
        global $wpdb;
        $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
        $out = array_fill_keys($user_ids, []);
        if ($user_ids === []) {
            return $out;
        }
        $table = Schema::grants_table();
        $in    = implode(',', array_fill(0, count($user_ids), '%d'));
        $rows  = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} WHERE user_id IN ({$in}) ORDER BY grant_date ASC, id ASC", $user_ids),
            ARRAY_A
        );
        foreach ((array) $rows as $r) {
            $out[(int) $r['user_id']][] = $r;
        }
        return $out;
    }

    /** 1件（取り消したものも）。 */
    public static function find(int $id): ?array
    {
        global $wpdb;
        $table = Schema::grants_table();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /** 取り消していない付与の件数（全社員。管理を始めた日を変えてよいかの判定用）。 */
    public static function count_active(): int
    {
        global $wpdb;
        $table = Schema::grants_table();
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE voided_at IS NULL"); // テーブル名は内部定義
    }

    /**
     * 会社独自の追加付与を1件保存する（09 §5.5。Phase 5z-6）。
     *
     * @param array{grant_date:string, expires_on:string, granted_days:float, note:string} $values GrantEditRule::validate_extra の values
     * @return int|false 付与のID
     */
    public static function insert_extra(int $user_id, array $values, int $created_by, string $now)
    {
        global $wpdb;
        $ok = $wpdb->insert(Schema::grants_table(), [
            'user_id'       => $user_id,
            'leave_kind'    => 'annual',
            'grant_type'    => self::TYPE_EXTRA,
            'grant_date'    => $values['grant_date'],
            'expires_on'    => $values['expires_on'],
            'granted_days'  => number_format((float) $values['granted_days'], 1, '.', ''),
            'granted_hours' => 0,
            'note'          => $values['note'],
            'created_by'    => $created_by,
            'created_at'    => $now,
        ], ['%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s']);
        return $ok === false ? false : (int) $wpdb->insert_id;
    }

    /**
     * 付与を取り消す（物理削除しない。voided_at・voided_by・void_reason を入れる）。
     * 社員IDも条件に入れる（別の社員の付与を取り消さない）。すでに取り消してあれば false。
     */
    public static function void(int $id, int $user_id, int $voided_by, string $reason, string $now): bool
    {
        global $wpdb;
        $table = Schema::grants_table();
        $n = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET voided_at = %s, voided_by = %d, void_reason = %s WHERE id = %d AND user_id = %d AND voided_at IS NULL",
            $now, $voided_by, $reason, $id, $user_id
        ));
        return $n === 1;
    }

    /**
     * 取り消していない移行時の残日数の「社員ID|付与日」（取り込みの重複チェック用）。
     *
     * @param array<int, int> $user_ids
     * @return array<int, string>
     */
    public static function active_opening_keys(array $user_ids): array
    {
        global $wpdb;
        $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
        if ($user_ids === []) {
            return [];
        }
        $table = Schema::grants_table();
        $in    = implode(',', array_fill(0, count($user_ids), '%d'));
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, grant_date FROM {$table} WHERE grant_type = %s AND voided_at IS NULL AND user_id IN ({$in})",
                array_merge([self::TYPE_OPENING], $user_ids)
            ),
            ARRAY_A
        );
        $keys = [];
        foreach ((array) $rows as $r) {
            $keys[] = (int) $r['user_id'] . '|' . (string) $r['grant_date'];
        }
        return $keys;
    }

    /**
     * 移行時の残日数をまとめて保存する（1件でも失敗したら全部戻す）。
     *
     * @param array<int, array{user_id:int, grant_date:string, expires_on:string, granted_days:float, granted_hours:int}> $rows
     * @return int|\WP_Error 保存した件数
     */
    public static function insert_openings(array $rows, int $created_by, string $now)
    {
        global $wpdb;
        $table = Schema::grants_table();

        DbTransaction::begin();
        foreach ($rows as $r) {
            $ok = $wpdb->insert($table, [
                'user_id'       => (int) $r['user_id'],
                'leave_kind'    => 'annual',
                'grant_type'    => self::TYPE_OPENING,
                'grant_date'    => (string) $r['grant_date'],
                'expires_on'    => (string) $r['expires_on'],
                'granted_days'  => number_format((float) $r['granted_days'], 1, '.', ''),
                'granted_hours' => (int) $r['granted_hours'],
                'note'          => '移行時の残日数（CSV取り込み）',
                'created_by'    => $created_by,
                'created_at'    => $now,
            ], ['%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s']);
            if ($ok === false) {
                DbTransaction::rollback();
                return new \WP_Error('insert_failed', '保存の途中で失敗したため、取り込みを取りやめました（1件も保存していません）。');
            }
        }
        if (!DbTransaction::commit()) {
            return new \WP_Error('insert_failed', '保存の途中で失敗したため、取り込みを取りやめました（1件も保存していません）。');
        }
        return count($rows);
    }
}
