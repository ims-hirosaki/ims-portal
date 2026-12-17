<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 稟議（wp_approvals）と入力項目（wp_approval_meta）の読み書き（05 §6.3・§6.4）。
 *
 * ・入力項目は「_」で始まらない meta_key。「_」で始まるもの（'_route_snapshot'・'_rollback_snapshot' など）は
 *   システムが書く記録で、入力項目の入れ直しでは消さない。
 * ・作成・更新日時はサイトの時刻（current_time('mysql')）で書く。列の既定値（DBの現在時刻）はサーバーの時間帯で
 *   ずれることがあるため頼らない（他モジュールの提出日時などと同じ扱い）。
 * ・物理削除するのは、一度も提出していない下書きだけ（2026-12-17 ユーザー確認済み。§8.4 の永続保持は提出後の申請が対象）。
 */
final class ApprovalRepository
{
    public static function find(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::approvals_table() . ' WHERE id = %d', $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /** 本人の申請だけ返す（他人の申請は null）。 */
    public static function find_owned(int $id, int $user_id): ?array
    {
        $row = self::find($id);
        return $row !== null && (int) $row['user_id'] === $user_id ? $row : null;
    }

    /**
     * 入力項目（「_」で始まる記録は除く）。
     *
     * @return array<string, string>
     */
    public static function input_meta(int $approval_id): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT meta_key, meta_value FROM ' . Schema::meta_table() . ' WHERE approval_id = %d ORDER BY id',
            $approval_id
        ), ARRAY_A);
        $meta = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            if (!str_starts_with((string) $r['meta_key'], '_')) {
                $meta[(string) $r['meta_key']] = (string) $r['meta_value'];
            }
        }
        return $meta;
    }

    /**
     * 下書きを作る（申請と入力項目を1つのトランザクションで）。
     *
     * @param array<string, string> $meta
     * @return int|null 申請ID（失敗時は null）
     */
    public static function create_draft(int $user_id, int $type_id, array $meta): ?int
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        $ok = $wpdb->insert(Schema::approvals_table(), [
            'user_id'          => $user_id,
            'approval_type_id' => $type_id,
            'status'           => ApprovalStateMachine::DRAFT,
            'created_at'       => current_time('mysql'),
            'updated_at'       => current_time('mysql'),
        ]) !== false;
        $id = $ok ? (int) $wpdb->insert_id : 0;
        $ok = $ok && $id > 0 && self::insert_meta($id, $meta);
        $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        return $ok ? $id : null;
    }

    /**
     * 下書きの種類と入力項目を入れ直す（1つのトランザクション）。下書きのときだけ書き換える。
     *
     * @param array<string, string> $meta
     */
    public static function update_draft(int $id, int $type_id, array $meta): bool
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        // 行をロックして下書きのままか確かめる（同じ秒の再保存では UPDATE の変更行数が 0 になるため、行数では判定しない）
        $status = $wpdb->get_var($wpdb->prepare('SELECT status FROM ' . Schema::approvals_table() . ' WHERE id = %d FOR UPDATE', $id));
        $ok = $status === ApprovalStateMachine::DRAFT
            && $wpdb->query($wpdb->prepare(
                'UPDATE ' . Schema::approvals_table() . ' SET approval_type_id = %d, updated_at = %s WHERE id = %d',
                $type_id,
                current_time('mysql'),
                $id
            )) !== false
            && $wpdb->query($wpdb->prepare('DELETE FROM ' . Schema::meta_table() . " WHERE approval_id = %d AND meta_key NOT LIKE %s", $id, '\_%')) !== false
            && self::insert_meta($id, $meta);
        $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        return $ok;
    }

    /**
     * 提出する（05 §5.1.1「提出する」）。申請・入力項目・提出時点の承認ルートを1つのトランザクションで書く。
     * $id が null なら新しく作って提出、あれば本人の下書きを提出に切り替える（下書きのままのときだけ）。
     *
     * @param array<string, string> $meta 入力項目（「_」で始まるキーは無視）
     * @param string $route_snapshot ApprovalRouteResolver::encode_snapshot() の結果（'_route_snapshot' に入れる）
     * @return int|null 申請ID（失敗時・下書きでなくなっていたときは null）
     */
    public static function submit(?int $id, int $user_id, int $type_id, array $meta, string $route_snapshot, int $total_steps): ?int
    {
        global $wpdb;
        $a = Schema::approvals_table();
        $m = Schema::meta_table();
        $wpdb->query('START TRANSACTION');

        if ($id === null) {
            $ok = $wpdb->insert($a, [
                'user_id'          => $user_id,
                'approval_type_id' => $type_id,
                'status'           => ApprovalStateMachine::PENDING,
                'current_step'     => 1,
                'total_steps'      => $total_steps,
                'submitted_at'     => current_time('mysql'),
                'created_at'       => current_time('mysql'),
                'updated_at'       => current_time('mysql'),
            ]) !== false;
            $id = $ok ? (int) $wpdb->insert_id : 0;
            $ok = $ok && $id > 0;
        } else {
            // 行をロックして、本人の下書きのままか確かめる（二重提出・別画面での提出を防ぐ）
            $row = $wpdb->get_row($wpdb->prepare("SELECT status, user_id FROM {$a} WHERE id = %d FOR UPDATE", $id), ARRAY_A);
            $ok = is_array($row)
                && (string) $row['status'] === ApprovalStateMachine::DRAFT
                && (int) $row['user_id'] === $user_id
                && $wpdb->query($wpdb->prepare(
                    "UPDATE {$a} SET approval_type_id = %d, status = %s, current_step = 1, total_steps = %d, submitted_at = %s, updated_at = %s WHERE id = %d",
                    $type_id,
                    ApprovalStateMachine::PENDING,
                    $total_steps,
                    current_time('mysql'),
                    current_time('mysql'),
                    $id
                )) !== false
                && $wpdb->query($wpdb->prepare("DELETE FROM {$m} WHERE approval_id = %d AND (meta_key NOT LIKE %s OR meta_key = %s)", $id, '\\_%', '_route_snapshot')) !== false;
        }

        $ok = $ok
            && self::insert_meta($id, $meta)
            && $wpdb->insert($m, ['approval_id' => $id, 'meta_key' => '_route_snapshot', 'meta_value' => $route_snapshot]) !== false;
        $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        return $ok ? $id : null;
    }

    /** 提出時点の承認ルート（'_route_snapshot'）。無ければ null。 */
    public static function route_snapshot(int $approval_id): ?array
    {
        global $wpdb;
        $json = $wpdb->get_var($wpdb->prepare(
            'SELECT meta_value FROM ' . Schema::meta_table() . ' WHERE approval_id = %d AND meta_key = %s ORDER BY id DESC LIMIT 1',
            $approval_id,
            '_route_snapshot'
        ));
        return ApprovalRouteResolver::decode_snapshot(is_string($json) ? $json : null);
    }

    /**
     * 一度も提出していない本人の下書きを消す（申請と入力項目）。
     */
    public static function delete_draft(int $id, int $user_id): bool
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . Schema::approvals_table() . ' WHERE id = %d AND user_id = %d AND status = %s AND submitted_at IS NULL',
            $id,
            $user_id,
            ApprovalStateMachine::DRAFT
        ));
        $ok = $deleted !== false && $deleted > 0
            && $wpdb->query($wpdb->prepare('DELETE FROM ' . Schema::meta_table() . ' WHERE approval_id = %d', $id)) !== false;
        $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        return $ok;
    }

    /**
     * 本人の下書き（新しい順）。
     *
     * @return array<int, array{id:int, approval_type_id:int, type_name:string, updated_at:string}>
     */
    public static function drafts_for_user(int $user_id): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.id, a.approval_type_id, t.type_name, a.updated_at FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . ' WHERE a.user_id = %d AND a.status = %s ORDER BY a.updated_at DESC, a.id DESC',
            $user_id,
            ApprovalStateMachine::DRAFT
        ), ARRAY_A);
        return array_map(static fn(array $r): array => [
            'id'               => (int) $r['id'],
            'approval_type_id' => (int) $r['approval_type_id'],
            'type_name'        => (string) $r['type_name'],
            'updated_at'       => (string) $r['updated_at'],
        ], is_array($rows) ? $rows : []);
    }

    /**
     * 出張手当に紐付けられる本人の出張申請（審査中・決裁完了。新しい順）。
     *
     * @return array<int, array{id:int, status:string, trip_start_date:string, trip_end_date:string, destination:string}>
     */
    public static function linkable_trips(int $user_id): array
    {
        global $wpdb;
        $a = Schema::approvals_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.status,
                (SELECT meta_value FROM " . Schema::meta_table() . " m WHERE m.approval_id = a.id AND m.meta_key = 'trip_start_date' LIMIT 1) AS trip_start_date,
                (SELECT meta_value FROM " . Schema::meta_table() . " m WHERE m.approval_id = a.id AND m.meta_key = 'trip_end_date' LIMIT 1) AS trip_end_date,
                (SELECT meta_value FROM " . Schema::meta_table() . " m WHERE m.approval_id = a.id AND m.meta_key = 'destination' LIMIT 1) AS destination
             FROM {$a} a JOIN " . Schema::types_table() . " t ON t.id = a.approval_type_id
             WHERE a.user_id = %d AND t.type_code = %s AND a.status IN (%s, %s)
             ORDER BY a.id DESC",
            $user_id,
            ApprovalTypeCatalog::BUSINESS_TRIP,
            ApprovalStateMachine::PENDING,
            ApprovalStateMachine::CONFIRMED
        ), ARRAY_A);
        return array_map(static fn(array $r): array => [
            'id'              => (int) $r['id'],
            'status'          => (string) $r['status'],
            'trip_start_date' => (string) ($r['trip_start_date'] ?? ''),
            'trip_end_date'   => (string) ($r['trip_end_date'] ?? ''),
            'destination'     => (string) ($r['destination'] ?? ''),
        ], is_array($rows) ? $rows : []);
    }

    /** @param array<string, string> $meta */
    private static function insert_meta(int $id, array $meta): bool
    {
        global $wpdb;
        foreach ($meta as $key => $value) {
            if (str_starts_with((string) $key, '_')) {
                continue; // システムの記録は入力項目として書かない
            }
            if ($wpdb->insert(Schema::meta_table(), ['approval_id' => $id, 'meta_key' => (string) $key, 'meta_value' => (string) $value]) === false) {
                return false;
            }
        }
        return true;
    }
}
