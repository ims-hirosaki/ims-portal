<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Support\DbTransaction;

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
    /** 画面を開いたあとに再提出されていて、決裁を止めたときの文（A31） */
    public const RESUBMITTED_MESSAGE = 'この画面を開いたあとに、申請が再提出されています。画面を開き直して、新しい内容を確認してから決裁してください。';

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
     * 提出する（05 §5.1.1「提出する」・§3.2 再提出）。申請・入力項目・提出時点の承認ルート・提出ログを1つのトランザクションで書く。
     * $id が null なら新しく作って提出、あれば本人の下書き・差し戻しの申請を提出に切り替える（ステップ1から）。
     *
     * @param array<string, string> $meta 入力項目（「_」で始まるキーは無視）
     * @param string $route_snapshot ApprovalRouteResolver::encode_snapshot() の結果（'_route_snapshot' に入れる）
     * @return int|null 申請ID（失敗時・提出できる状態でなくなっていたときは null）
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
            // 行をロックして、本人の下書き・差し戻しのままか確かめる（二重提出・別画面での提出を防ぐ）
            $row = $wpdb->get_row($wpdb->prepare("SELECT status, user_id FROM {$a} WHERE id = %d FOR UPDATE", $id), ARRAY_A);
            $ok = is_array($row)
                && ApprovalStateMachine::is_editable((string) $row['status'])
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
            && $wpdb->insert($m, ['approval_id' => $id, 'meta_key' => '_route_snapshot', 'meta_value' => $route_snapshot]) !== false
            && self::insert_log($id, 0, $user_id, 'submitted', null);
        $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        return $ok ? $id : null;
    }

    /**
     * 本人が取り下げる（§3.2）。審査中・差し戻しのときだけ。ステータスとログを1つのトランザクションで書く。
     */
    public static function withdraw(int $id, int $user_id, ?string $comment): bool
    {
        global $wpdb;
        $a = Schema::approvals_table();
        $wpdb->query('START TRANSACTION');
        $row = $wpdb->get_row($wpdb->prepare("SELECT status, user_id, current_step FROM {$a} WHERE id = %d FOR UPDATE", $id), ARRAY_A);
        $ok = is_array($row)
            && (int) $row['user_id'] === $user_id
            && in_array((string) $row['status'], [ApprovalStateMachine::PENDING, ApprovalStateMachine::REJECTED], true)
            && $wpdb->query($wpdb->prepare(
                "UPDATE {$a} SET status = %s, updated_at = %s WHERE id = %d",
                ApprovalStateMachine::WITHDRAWN,
                current_time('mysql'),
                $id
            )) !== false
            && self::insert_log($id, (int) $row['current_step'], $user_id, 'withdrawn', $comment);
        $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
        return $ok;
    }

    /**
     * 本人の提出済みの申請（下書き以外。新しく提出した順）。
     *
     * @return array<int, array<string, mixed>> wp_approvals の列＋type_name・type_code
     */
    public static function history_for_user(int $user_id): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.*, t.type_name, t.type_code FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . ' WHERE a.user_id = %d AND a.status <> %s ORDER BY a.submitted_at DESC, a.id DESC',
            $user_id,
            ApprovalStateMachine::DRAFT
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    /**
     * 複数の申請の入力項目と承認ルートの記録をまとめて読む。
     *
     * @param int[] $ids
     * @return array<int, array{input:array<string,string>, steps:?array}>
     */
    public static function details_for(array $ids): array
    {
        global $wpdb;
        $out = [];
        foreach ($ids as $id) {
            $out[(int) $id] = ['input' => [], 'steps' => null];
        }
        if ($out === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($out), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT approval_id, meta_key, meta_value FROM ' . Schema::meta_table() . " WHERE approval_id IN ({$in}) ORDER BY id",
            ...array_keys($out)
        ), ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $r) {
            $aid = (int) $r['approval_id'];
            $key = (string) $r['meta_key'];
            if ($key === '_route_snapshot') {
                $out[$aid]['steps'] = ApprovalRouteResolver::decode_snapshot((string) $r['meta_value']);
            } elseif (!str_starts_with($key, '_')) {
                $out[$aid]['input'][$key] = (string) $r['meta_value'];
            }
        }
        return $out;
    }

    /**
     * 複数の申請の承認ログ（古い順）。
     *
     * @param int[] $ids
     * @return array<int, array<int, array{step_order:int, approver_id:int, action:string, comment:?string, acted_at:string}>>
     */
    public static function logs_for(array $ids): array
    {
        global $wpdb;
        $out = [];
        foreach ($ids as $id) {
            $out[(int) $id] = [];
        }
        if ($out === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($out), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT approval_id, step_order, approver_id, action, comment, acted_at FROM ' . Schema::logs_table() . " WHERE approval_id IN ({$in}) ORDER BY acted_at, id",
            ...array_keys($out)
        ), ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $r) {
            $out[(int) $r['approval_id']][] = [
                'step_order'  => (int) $r['step_order'],
                'approver_id' => (int) $r['approver_id'],
                'action'      => (string) $r['action'],
                'comment'     => $r['comment'] !== null ? (string) $r['comment'] : null,
                'acted_at'    => (string) $r['acted_at'],
            ];
        }
        return $out;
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

    /** この領収書（token）が、どこかの申請に付いているか（5ab-8。読めなかったときは「付いている」とみなして消さない）。 */
    public static function is_receipt_used(string $token): bool
    {
        global $wpdb;
        $count = $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Schema::meta_table() . " WHERE meta_key = 'receipt_file' AND meta_value = %s",
            $token
        ));
        return $count === null || (int) $count > 0;
    }

    /** 本人の下書きに付いている領収書の数（5ab-8）。 */
    public static function count_draft_receipts(int $user_id): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Schema::approvals_table() . ' a INNER JOIN ' . Schema::meta_table() . " m
               ON m.approval_id = a.id AND m.meta_key = 'receipt_file' AND m.meta_value <> ''
             WHERE a.user_id = %d AND a.status = %s",
            $user_id,
            ApprovalStateMachine::DRAFT
        ));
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

    /**
     * 審査中の申請すべて（承認ルートの記録つき。古く提出した順）。承認待ちの絞り込みは ApprovalReviewCalculator で行う。
     * 承認者は JSON の記録の中にしか無いため SQL では絞らない（社内の審査中件数なら全件読んでも軽い）。
     *
     * @return array<int, array<string, mixed>> wp_approvals の列＋type_name・type_code・steps
     */
    public static function pending_with_steps(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.*, t.type_name, t.type_code, m.meta_value AS route_snapshot FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . ' LEFT JOIN ' . Schema::meta_table() . " m ON m.approval_id = a.id AND m.meta_key = '_route_snapshot'"
            . ' WHERE a.status = %s ORDER BY a.submitted_at, a.id',
            ApprovalStateMachine::PENDING
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $r['steps'] = ApprovalRouteResolver::decode_snapshot($r['route_snapshot'] !== null ? (string) $r['route_snapshot'] : null);
            unset($r['route_snapshot']);
            $out[] = $r;
        }
        return $out;
    }

    /**
     * 本人の、まだ決裁されていない（審査中・差し戻し）勤怠にかかわる申請（有給休暇・残業・遅刻早退）。
     * 勤怠の月次提出を止める判定に使う（5j-2・5k）。期間は有給なら開始日〜終了日、残業・遅刻早退は対象日。
     *
     * @return array<int, array{id:string, status:string, type_code:string, type_name:string, start_date:?string, end_date:?string}>
     */
    public static function open_attendance_applications_for_user(int $user_id): array
    {
        global $wpdb;
        $m = Schema::meta_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.id, a.status, t.type_code, t.type_name,'
            . ' COALESCE(ms.meta_value, mt.meta_value) AS start_date, COALESCE(me.meta_value, mt.meta_value) AS end_date'
            . ' FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . " LEFT JOIN {$m} ms ON ms.approval_id = a.id AND ms.meta_key = 'leave_start_date'"
            . " LEFT JOIN {$m} me ON me.approval_id = a.id AND me.meta_key = 'leave_end_date'"
            . " LEFT JOIN {$m} mt ON mt.approval_id = a.id AND mt.meta_key = 'target_date'"
            . ' WHERE a.user_id = %d AND t.type_code IN (%s, %s, %s) AND a.status IN (%s, %s) ORDER BY a.id',
            $user_id,
            ApprovalTypeCatalog::PAID_LEAVE,
            ApprovalTypeCatalog::OVERTIME,
            ApprovalTypeCatalog::LATE_EARLY,
            ApprovalStateMachine::PENDING,
            ApprovalStateMachine::REJECTED
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    /**
     * 本人の、審査中・差し戻しの有給休暇申請と入力（区分・期間・時間数）。$exclude_id の申請は除く（5z-9。09 の「申請中」の分）。
     *
     * @return array<int, array{id:string, leave_type:?string, start_date:?string, end_date:?string, leave_hours:?string}>
     */
    public static function open_paid_leave_inputs_for_user(int $user_id, int $exclude_id = 0): array
    {
        global $wpdb;
        $m = Schema::meta_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.id, mk.meta_value AS leave_type, ms.meta_value AS start_date, COALESCE(me.meta_value, ms.meta_value) AS end_date, mh.meta_value AS leave_hours'
            . ' FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . " LEFT JOIN {$m} mk ON mk.approval_id = a.id AND mk.meta_key = 'leave_type'"
            . " LEFT JOIN {$m} ms ON ms.approval_id = a.id AND ms.meta_key = 'leave_start_date'"
            . " LEFT JOIN {$m} me ON me.approval_id = a.id AND me.meta_key = 'leave_end_date'"
            . " LEFT JOIN {$m} mh ON mh.approval_id = a.id AND mh.meta_key = 'leave_hours'"
            . ' WHERE a.user_id = %d AND t.type_code = %s AND a.status IN (%s, %s) AND a.id <> %d ORDER BY a.id',
            $user_id,
            ApprovalTypeCatalog::PAID_LEAVE,
            ApprovalStateMachine::PENDING,
            ApprovalStateMachine::REJECTED,
            $exclude_id
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    /**
     * 複数の社員の、決裁済みの有給休暇申請のうち、終了日が $from 以降のもの（5z-10。09 の取得の一覧に申請番号を出すため）。
     *
     * @param array<int, int> $user_ids
     * @return array<int, array{id:string, user_id:string, start_date:?string, end_date:?string}>
     */
    public static function confirmed_paid_leaves_for_users(array $user_ids, string $from): array
    {
        global $wpdb;
        $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
        if ($user_ids === []) {
            return [];
        }
        $m = Schema::meta_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.id, a.user_id, ms.meta_value AS start_date, COALESCE(me.meta_value, ms.meta_value) AS end_date'
            . ' FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . " JOIN {$m} ms ON ms.approval_id = a.id AND ms.meta_key = 'leave_start_date'"
            . " LEFT JOIN {$m} me ON me.approval_id = a.id AND me.meta_key = 'leave_end_date'"
            . ' WHERE a.user_id IN (' . implode(',', array_fill(0, count($user_ids), '%d')) . ') AND t.type_code = %s AND a.status = %s'
            . ' AND COALESCE(me.meta_value, ms.meta_value) >= %s ORDER BY a.id',
            ...array_merge($user_ids, [ApprovalTypeCatalog::PAID_LEAVE, ApprovalStateMachine::CONFIRMED, $from])
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    /**
     * 本人の、決裁済みの有給休暇申請のうち、期間（両端を含む）に1日でも重なるもの（5w）。
     * 月次勤務表で、その日の勤怠フラグを変えられないようにするために使う。取り消した申請は含まない。
     *
     * @return array<int, array{id:string, start_date:?string, end_date:?string}>
     */
    public static function confirmed_paid_leaves_for_user(int $user_id, string $start, string $end): array
    {
        global $wpdb;
        $m = Schema::meta_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.id, ms.meta_value AS start_date, COALESCE(me.meta_value, ms.meta_value) AS end_date'
            . ' FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . " JOIN {$m} ms ON ms.approval_id = a.id AND ms.meta_key = 'leave_start_date'"
            . " LEFT JOIN {$m} me ON me.approval_id = a.id AND me.meta_key = 'leave_end_date'"
            . ' WHERE a.user_id = %d AND t.type_code = %s AND a.status = %s'
            . ' AND ms.meta_value <= %s AND COALESCE(me.meta_value, ms.meta_value) >= %s ORDER BY a.id',
            $user_id,
            ApprovalTypeCatalog::PAID_LEAVE,
            ApprovalStateMachine::CONFIRMED,
            $end,
            $start
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    /**
     * 稟議管理画面（§5.3。5l-1）の一覧。下書きは出さない（本人だけのもの）。提出日の新しい順。
     * 対象期間は、申請の種類ごとの日付（有給の開始〜終了・対象日・出張の開始〜終了・手当の対象期間）が1日でも重なるもの。
     *
     * @param array{type_id:int, status:string, user_id:int, from:string, to:string} $f ApprovalAdminPresenter::filters() で整えたもの
     * @return array{rows:array<int, array<string, mixed>>, total:int}
     */
    public static function admin_search(array $f, int $limit, int $offset): array
    {
        global $wpdb;
        $m = Schema::meta_table();
        $start = "COALESCE(ms.meta_value, mt.meta_value, mts.meta_value, mps.meta_value)";
        $end   = "COALESCE(me.meta_value, mte.meta_value, mpe.meta_value, {$start})";
        $from  = ' FROM ' . Schema::approvals_table() . ' a JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . " LEFT JOIN {$m} ms ON ms.approval_id = a.id AND ms.meta_key = 'leave_start_date'"
            . " LEFT JOIN {$m} me ON me.approval_id = a.id AND me.meta_key = 'leave_end_date'"
            . " LEFT JOIN {$m} mt ON mt.approval_id = a.id AND mt.meta_key = 'target_date'"
            . " LEFT JOIN {$m} mts ON mts.approval_id = a.id AND mts.meta_key = 'trip_start_date'"
            . " LEFT JOIN {$m} mte ON mte.approval_id = a.id AND mte.meta_key = 'trip_end_date'"
            . " LEFT JOIN {$m} mps ON mps.approval_id = a.id AND mps.meta_key = 'period_start'"
            . " LEFT JOIN {$m} mpe ON mpe.approval_id = a.id AND mpe.meta_key = 'period_end'"
            . " LEFT JOIN {$m} mr ON mr.approval_id = a.id AND mr.meta_key = '_rollback_snapshot'";
        $where = ['a.status <> %s'];
        $args  = [ApprovalStateMachine::DRAFT];
        if ($f['type_id'] > 0) {
            $where[] = 'a.approval_type_id = %d';
            $args[]  = $f['type_id'];
        }
        if ($f['status'] !== '') {
            $where[] = 'a.status = %s';
            $args[]  = $f['status'];
        }
        if ($f['user_id'] > 0) {
            $where[] = 'a.user_id = %d';
            $args[]  = $f['user_id'];
        }
        if ($f['from'] !== '') {
            $where[] = "{$end} >= %s";
            $args[]  = $f['from'];
        }
        if ($f['to'] !== '') {
            $where[] = "{$start} <= %s";
            $args[]  = $f['to'];
        }
        $sql_where = ' WHERE ' . implode(' AND ', $where);

        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*)' . $from . $sql_where, $args));
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, t.type_name, t.type_code, (mr.meta_value IS NOT NULL) AS has_snapshot" . $from . $sql_where
            . ' ORDER BY a.submitted_at DESC, a.id DESC LIMIT %d OFFSET %d',
            array_merge($args, [$limit, $offset])
        ), ARRAY_A);
        return ['rows' => is_array($rows) ? $rows : [], 'total' => $total];
    }

    /**
     * 稟議管理画面のサマリー（§5.3）。今月決裁完了は confirmed_at が [$month_from, $month_to) のもの（取消済みも数える）。
     *
     * @return array{pending:int, rejected:int, confirmed_this_month:int, cancelled:int}
     */
    public static function admin_summary(string $month_from, string $month_to): array
    {
        global $wpdb;
        $a   = Schema::approvals_table();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT SUM(status = %s) AS pending, SUM(status = %s) AS rejected,
                    SUM(confirmed_at >= %s AND confirmed_at < %s) AS confirmed_this_month, SUM(status = %s) AS cancelled FROM {$a}",
            ApprovalStateMachine::PENDING,
            ApprovalStateMachine::REJECTED,
            $month_from,
            $month_to,
            ApprovalStateMachine::CANCELLED
        ), ARRAY_A);
        return [
            'pending'              => (int) ($row['pending'] ?? 0),
            'rejected'             => (int) ($row['rejected'] ?? 0),
            'confirmed_this_month' => (int) ($row['confirmed_this_month'] ?? 0),
            'cancelled'            => (int) ($row['cancelled'] ?? 0),
        ];
    }

    /** 決裁完了の連動で残した '_rollback_snapshot'（無ければ null）。 */
    public static function rollback_snapshot(int $approval_id): ?string
    {
        global $wpdb;
        $v = $wpdb->get_var($wpdb->prepare(
            'SELECT meta_value FROM ' . Schema::meta_table() . " WHERE approval_id = %d AND meta_key = '_rollback_snapshot' ORDER BY id DESC LIMIT 1",
            $approval_id
        ));
        return $v !== null ? (string) $v : null;
    }

    /** 申請1件（種類の名前・コードつき）。 */
    public static function find_with_type(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT a.*, t.type_name, t.type_code FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id WHERE a.id = %d',
            $id
        ), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /** 本人の申請のうち、そのステータスのものの件数（ダッシュボードの「差し戻し」。5o-1）。 */
    public static function count_own_by_status(int $user_id, string $status): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Schema::approvals_table() . ' WHERE user_id = %d AND status = %s',
            $user_id,
            $status
        ));
    }

    /** 差し戻し中で、いちばん新しい差し戻しがその人によるものの件数（§5.2.1「差し戻し中（自分起因）」）。 */
    public static function count_rejected_by(int $user_id): int
    {
        global $wpdb;
        $l = Schema::logs_table();
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Schema::approvals_table() . " a WHERE a.status = %s
               AND (SELECT l.approver_id FROM {$l} l WHERE l.approval_id = a.id AND l.action = 'rejected' ORDER BY l.id DESC LIMIT 1) = %d",
            ApprovalStateMachine::REJECTED,
            $user_id
        ));
    }

    /** その人が期間内に決裁（承認・差し戻し・却下）した回数（§5.2.1「今月決裁した件数」）。$from 以上 $to 未満。 */
    public static function count_decided_by(int $user_id, string $from, string $to): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Schema::logs_table() . " WHERE approver_id = %d
               AND action IN ('step_approved', 'final_approved', 'rejected', 'dismissed') AND acted_at >= %s AND acted_at < %s",
            $user_id,
            $from,
            $to
        ));
    }

    /**
     * 承認・差し戻し・却下を書く（§3.2）。ステータス・ステップ・ログを1つのトランザクションで。
     * 行をロックし、画面を開いたときと同じ「審査中・同じステップ」のときだけ書く（二重操作・同時操作を防ぐ）。
     * $expected_submitted_at を渡すと、提出日時も同じ（＝再提出されていない）ときだけ書く（A31）。
     *
     * 決裁完了（confirmed）になるときは、同じトランザクションの中で `ims_approval_confirm_linkage` フィルタを呼ぶ
     * （§4.1 の他モジュールへの連動。5j・5k で接続する）。true 以外が返れば全体を取り消す。
     * 連動先の処理が自分でトランザクションを張っても途中で確定しないよう、DbTransaction を使う（5j-3）。
     *
     * @return true|\WP_Error
     */
    public static function apply_decision(int $id, int $expected_step, string $new_status, int $new_step, string $log_action, int $actor_id, ?string $comment, ?string $expected_submitted_at = null)
    {
        global $wpdb;
        $a = Schema::approvals_table();
        DbTransaction::begin();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$a} WHERE id = %d FOR UPDATE", $id), ARRAY_A);
        if (!is_array($row) || (string) $row['status'] !== ApprovalStateMachine::PENDING || (int) $row['current_step'] !== $expected_step) {
            DbTransaction::rollback();
            return new \WP_Error('invalid_status', 'この申請はすでに状態が変わっています。画面を開き直してください。');
        }
        if ($expected_submitted_at !== null && (string) $row['submitted_at'] !== $expected_submitted_at) {
            DbTransaction::rollback();
            return new \WP_Error('invalid_status', self::RESUBMITTED_MESSAGE);
        }
        $now = current_time('mysql');
        $ok = $wpdb->query($new_status === ApprovalStateMachine::CONFIRMED
            ? $wpdb->prepare("UPDATE {$a} SET status = %s, current_step = %d, confirmed_at = %s, updated_at = %s WHERE id = %d", $new_status, $new_step, $now, $now, $id)
            : $wpdb->prepare("UPDATE {$a} SET status = %s, current_step = %d, updated_at = %s WHERE id = %d", $new_status, $new_step, $now, $id)
        ) !== false
            && self::insert_log($id, $expected_step, $actor_id, $log_action, $comment);
        if (!$ok) {
            DbTransaction::rollback();
            return new \WP_Error('db_error', '保存に失敗しました。もう一度お試しください。');
        }
        if ($new_status === ApprovalStateMachine::CONFIRMED) {
            /**
             * 決裁完了の連動（§4.1①）。トランザクションの中で呼ぶ。失敗したら WP_Error を返す。
             *
             * @param true|\WP_Error $result
             * @param array $approval 決裁直前の wp_approvals の行
             */
            $linked = apply_filters('ims_approval_confirm_linkage', true, $row);
            if ($linked !== true) {
                DbTransaction::rollback();
                $error = $linked instanceof \WP_Error ? $linked : new \WP_Error('linkage_failed', '決裁に伴う処理に失敗したため、承認を取り消しました。管理者に連絡してください。');
                self::report_linkage_failure($id, LinkageFailure::CONFIRM, $actor_id, $error);
                return $error;
            }
        }
        if (!DbTransaction::commit()) {
            $error = new \WP_Error('linkage_failed', '決裁に伴う処理に失敗したため、承認を取り消しました。管理者に連絡してください。');
            if ($new_status === ApprovalStateMachine::CONFIRMED) {
                self::report_linkage_failure($id, LinkageFailure::CONFIRM, $actor_id, $error);
            }
            return $error;
        }
        return true;
    }

    /**
     * 決裁完了の連動で書き換える前の値（'_rollback_snapshot'。§4.1。5l の取消で使う）を保存する。古いものは置き換える。
     * apply_decision のトランザクションの中で呼ぶ。
     */
    public static function save_rollback_snapshot(int $approval_id, string $json): bool
    {
        global $wpdb;
        $m = Schema::meta_table();
        if ($wpdb->query($wpdb->prepare("DELETE FROM {$m} WHERE approval_id = %d AND meta_key = '_rollback_snapshot'", $approval_id)) === false) {
            return false;
        }
        return $wpdb->insert($m, ['approval_id' => $approval_id, 'meta_key' => '_rollback_snapshot', 'meta_value' => $json]) !== false;
    }

    /**
     * 管理者取消（§3.2・§4.2。5l-2）。決裁完了の申請だけ、取消・ログ・勤怠の巻き戻しを1つのトランザクションで。
     * 巻き戻しは `ims_approval_cancel_linkage` フィルタ（PaidLeaveGuard・AttendanceRecordLinkage）が行う。true 以外なら全体を取り消す。
     *
     * @return true|\WP_Error
     */
    public static function apply_cancel(int $id, int $actor_id, string $comment)
    {
        global $wpdb;
        $a = Schema::approvals_table();
        DbTransaction::begin();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$a} WHERE id = %d FOR UPDATE", $id), ARRAY_A);
        if (!is_array($row) || (string) $row['status'] !== ApprovalStateMachine::CONFIRMED) {
            DbTransaction::rollback();
            return new \WP_Error('invalid_status', 'この申請はすでに状態が変わっています。画面を開き直してください。');
        }
        $now = current_time('mysql');
        $ok = $wpdb->query($wpdb->prepare(
            "UPDATE {$a} SET status = %s, cancelled_at = %s, cancelled_by = %d, updated_at = %s WHERE id = %d",
            ApprovalStateMachine::CANCELLED,
            $now,
            $actor_id,
            $now,
            $id
        )) !== false && self::insert_log($id, (int) $row['current_step'], $actor_id, 'cancelled', $comment);
        if (!$ok) {
            DbTransaction::rollback();
            return new \WP_Error('db_error', '保存に失敗しました。もう一度お試しください。');
        }
        /**
         * 管理者取消の巻き戻し（§4.2①）。トランザクションの中で呼ぶ。失敗したら WP_Error を返す。
         *
         * @param true|\WP_Error $result
         * @param array $approval 取消直前の wp_approvals の行
         */
        $restored = apply_filters('ims_approval_cancel_linkage', true, $row);
        if ($restored !== true) {
            DbTransaction::rollback();
            $error = $restored instanceof \WP_Error ? $restored : new \WP_Error('linkage_failed', '勤怠を元に戻す処理に失敗したため、取消をやめました。管理者に連絡してください。');
            self::report_linkage_failure($id, LinkageFailure::CANCEL, $actor_id, $error);
            return $error;
        }
        if (!DbTransaction::commit()) {
            $error = new \WP_Error('linkage_failed', '勤怠を元に戻す処理に失敗したため、取消をやめました。管理者に連絡してください。');
            self::report_linkage_failure($id, LinkageFailure::CANCEL, $actor_id, $error);
            return $error;
        }
        return true;
    }

    /**
     * 連動・巻き戻しの失敗を記録し、知らせる（修正管理表 A21）。トランザクションを戻した後に呼ぶ
     * （戻す前に書くと、記録も一緒に消えるため）。
     * ・申請の内部データ '_linkage_failure' に追記する（消さない。後から原因を追えるように）。
     * ・error_log に1行残す。
     * ・`ims_approval_linkage_failed` を発火する（ApprovalNotifier がチャットルームに1回知らせる）。
     * どれかが失敗しても、操作した人の画面にはエラーを返すだけで、ここでは止めない。
     */
    private static function report_linkage_failure(int $id, string $operation, int $actor_id, \WP_Error $error): void
    {
        global $wpdb;
        $record = LinkageFailure::record($operation, $actor_id, (string) $error->get_error_code(), (string) $error->get_error_message(), current_time('mysql'));
        $wpdb->insert(Schema::meta_table(), [
            'approval_id' => $id,
            'meta_key'    => LinkageFailure::META_KEY,
            'meta_value'  => (string) wp_json_encode($record, JSON_UNESCAPED_UNICODE),
        ]);
        error_log(LinkageFailure::log_line($id, $record));
        /**
         * 決裁の連動・取消の巻き戻しに失敗し、全体を元に戻した（A21）。
         *
         * @param int   $approval_id
         * @param array $record LinkageFailure::record() の結果
         */
        do_action('ims_approval_linkage_failed', $id, $record);
    }

    /** 承認ログを1行書く（§6.5。削除しない）。時刻はサイトの時刻。 */
    private static function insert_log(int $approval_id, int $step_order, int $actor_id, string $action, ?string $comment): bool
    {
        global $wpdb;
        return $wpdb->insert(Schema::logs_table(), [
            'approval_id' => $approval_id,
            'step_order'  => $step_order,
            'approver_id' => $actor_id,
            'action'      => $action,
            'comment'     => $comment,
            'acted_at'    => current_time('mysql'),
        ]) !== false;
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

    /**
     * その人・その日（target_date）の決裁完了の残業申請（5n-2）。
     *
     * @return array<int, array{id:int, approval_type_id:int, user_id:int}> 申請ID => 行
     */
    public static function confirmed_overtime_for(int $user_id, string $date): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.id, a.approval_type_id, a.user_id FROM ' . Schema::approvals_table() . ' a'
            . ' JOIN ' . Schema::types_table() . ' t ON t.id = a.approval_type_id'
            . ' JOIN ' . Schema::meta_table() . " m ON m.approval_id = a.id AND m.meta_key = 'target_date'"
            . ' WHERE a.user_id = %d AND a.status = %s AND t.type_code = %s AND m.meta_value = %s ORDER BY a.id',
            $user_id,
            ApprovalStateMachine::CONFIRMED,
            ApprovalTypeCatalog::OVERTIME,
            $date
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $out[(int) $r['id']] = ['id' => (int) $r['id'], 'approval_type_id' => (int) $r['approval_type_id'], 'user_id' => (int) $r['user_id']];
        }
        return $out;
    }

    /** 退勤打刻とのずれのアラートを記録する（5n-2。消さずに1件ずつ足す）。 */
    public static function add_divergence_alert(int $approval_id, string $json): bool
    {
        global $wpdb;
        return $wpdb->insert(Schema::meta_table(), ['approval_id' => $approval_id, 'meta_key' => '_divergence_alert', 'meta_value' => $json]) !== false;
    }

    /**
     * @param int[] $ids
     * @return array<int, string[]> 申請ID => アラートの記録（古い順）
     */
    public static function divergence_alerts(array $ids): array
    {
        global $wpdb;
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $in   = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT approval_id, meta_value FROM ' . Schema::meta_table() . " WHERE meta_key = '_divergence_alert' AND approval_id IN ({$in}) ORDER BY id",
            ...$ids
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $out[(int) $r['approval_id']][] = (string) $r['meta_value'];
        }
        return $out;
    }
}
