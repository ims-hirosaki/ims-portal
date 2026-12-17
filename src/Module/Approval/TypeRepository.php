<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 申請種別マスタの書き込み（05 §6.1・§2.1）。読み出しは RouteRepository::types()。
 * 種別は削除しない（過去の申請が種別IDを参照しているため。使わなくなったら無効にする）。
 */
final class TypeRepository
{
    /**
     * 一覧の名前・有効/無効・並び順をまとめて保存する（1つのトランザクション）。
     *
     * @param array<int, array{id:int, type_name:string, is_active:int, sort_order:int}> $rows TypeEditCalculator::normalize_list() の結果
     */
    public static function save_list(array $rows): bool
    {
        global $wpdb;
        $table = Schema::types_table();

        $wpdb->query('START TRANSACTION');
        $ok = true;
        foreach ($rows as $r) {
            $ok = $wpdb->update($table, [
                'type_name'  => $r['type_name'],
                'is_active'  => $r['is_active'],
                'sort_order' => $r['sort_order'],
            ], ['id' => $r['id']]) !== false;
            if (!$ok) {
                break;
            }
        }
        $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        return $ok;
    }

    /**
     * 種別を1つ追加する（並び順は末尾・有効）。type_code は ApprovalTypeCatalog::next_custom_code() で付ける。
     *
     * @return int|null 追加した種別ID（失敗時は null）
     */
    public static function add(string $type_name): ?int
    {
        global $wpdb;
        $table = Schema::types_table();

        $codes = $wpdb->get_col("SELECT type_code FROM {$table}");
        $max   = (int) $wpdb->get_var("SELECT COALESCE(MAX(sort_order), 0) FROM {$table}");
        $ok = $wpdb->insert($table, [
            'type_code'  => ApprovalTypeCatalog::next_custom_code(is_array($codes) ? $codes : []),
            'type_name'  => $type_name,
            'is_active'  => 1,
            'sort_order' => $max + 1,
        ]);
        return $ok ? (int) $wpdb->insert_id : null;
    }
}
