<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 申請種別マスタ・承認ルートマスタの読み書き（05 §6.1・§6.2）。
 *
 * ルートの保存は「その種別の行を全部消して入れ直す」（トランザクション内）。ルートはマスタで、
 * 提出済みの申請は提出時に承認者を '_route_snapshot' に固定しているため、入れ直しても進行中の申請に影響しない（§8.2）。
 */
final class RouteRepository
{
    /**
     * 申請種別の一覧（並び順）。
     *
     * @return array<int, array{id:int, type_code:string, type_name:string, is_active:int, sort_order:int}>
     */
    public static function types(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT id, type_code, type_name, is_active, sort_order FROM ' . Schema::types_table() . ' ORDER BY sort_order, id', ARRAY_A);
        return array_map(static fn(array $r): array => [
            'id'         => (int) $r['id'],
            'type_code'  => (string) $r['type_code'],
            'type_name'  => (string) $r['type_name'],
            'is_active'  => (int) $r['is_active'],
            'sort_order' => (int) $r['sort_order'],
        ], is_array($rows) ? $rows : []);
    }

    public static function type_exists(int $type_id): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Schema::types_table() . ' WHERE id = %d', $type_id)) > 0;
    }

    /**
     * 全種別のルート（種別ID => ステップの配列。step_order 順）。
     *
     * @return array<int, array<int, array{step_order:int, approver_type:string, approver_user_id:?int}>>
     */
    public static function all_routes(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT approval_type_id, step_order, approver_type, approver_user_id FROM ' . Schema::routes_table() . ' ORDER BY approval_type_id, step_order, id', ARRAY_A);
        $by = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $by[(int) $r['approval_type_id']][] = self::row($r);
        }
        return $by;
    }

    /**
     * 1種別のルート（step_order 順）。
     *
     * @return array<int, array{step_order:int, approver_type:string, approver_user_id:?int}>
     */
    public static function route_for_type(int $type_id): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT step_order, approver_type, approver_user_id FROM ' . Schema::routes_table() . ' WHERE approval_type_id = %d ORDER BY step_order, id',
            $type_id
        ), ARRAY_A);
        return array_map([self::class, 'row'], is_array($rows) ? $rows : []);
    }

    /**
     * 1種別のルートを入れ直し、種別の有効/無効も保存する（1つのトランザクション）。
     *
     * @param array<int, array{step_order:int, approver_type:string, approver_user_id:?int}> $steps RouteEditCalculator::normalize() の結果
     */
    public static function save(int $type_id, array $steps, bool $is_active): bool
    {
        global $wpdb;
        $routes = Schema::routes_table();

        $wpdb->query('START TRANSACTION');
        $ok = $wpdb->query($wpdb->prepare("DELETE FROM {$routes} WHERE approval_type_id = %d", $type_id)) !== false;
        foreach ($steps as $s) {
            if (!$ok) {
                break;
            }
            $ok = $wpdb->insert($routes, [
                'approval_type_id' => $type_id,
                'step_order'       => (int) $s['step_order'],
                'approver_type'    => (string) $s['approver_type'],
                'approver_user_id' => $s['approver_user_id'],
            ]) !== false;
        }
        if ($ok) {
            $ok = $wpdb->update(Schema::types_table(), ['is_active' => $is_active ? 1 : 0], ['id' => $type_id]) !== false;
        }
        $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        return $ok;
    }

    /** @return array{step_order:int, approver_type:string, approver_user_id:?int} */
    private static function row(array $r): array
    {
        return [
            'step_order'       => (int) $r['step_order'],
            'approver_type'    => (string) $r['approver_type'],
            'approver_user_id' => $r['approver_user_id'] !== null ? (int) $r['approver_user_id'] : null,
        ];
    }
}
