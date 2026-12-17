<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\BusinessRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 稟議の業務処理（05 §3・§5.1）。画面・REST はここを呼び、判定は純粋関数（ApprovalFormDefinition・ApprovalStateMachine・
 * ApprovalRouteResolver）に任せる。
 *
 * 5f-1：下書きの保存（新規・更新）と削除。下書き保存は入力の形式だけを見る（必須は提出 5f-2 で見る）。
 */
final class ApprovalService
{
    /**
     * 入力チェックに渡す情報（今日・選べる事業・紐付けられる出張申請）。
     *
     * @return array{today:string, business_ids:int[], trip_ids:int[]}
     */
    public static function form_context(int $user_id): array
    {
        return [
            'today'        => current_time('Y-m-d'),
            'business_ids' => array_map(static fn(array $b): int => (int) $b['business_id'], BusinessRepository::all(false)),
            'trip_ids'     => array_column(ApprovalRepository::linkable_trips($user_id), 'id'),
        ];
    }

    /**
     * 申請画面で選べる種類（有効で、フォームがあるもの。並び順）。
     *
     * @return array<int, array{id:int, type_code:string, type_name:string, form_key:string}>
     */
    public static function selectable_types(): array
    {
        $types = [];
        foreach (RouteRepository::types() as $t) {
            $form = ApprovalFormDefinition::form_key($t['type_code']);
            if ($t['is_active'] && $form !== null) {
                $types[] = ['id' => $t['id'], 'type_code' => $t['type_code'], 'type_name' => $t['type_name'], 'form_key' => $form];
            }
        }
        return $types;
    }

    /**
     * 下書きを保存する。$approval_id が null なら新しく作る。
     *
     * @param array<string, mixed> $input
     * @return array{id:int}|\WP_Error
     */
    public static function save_draft(int $user_id, int $type_id, array $input, ?int $approval_id)
    {
        $type = null;
        foreach (self::selectable_types() as $t) {
            if ($t['id'] === $type_id) {
                $type = $t;
            }
        }
        if ($type === null) {
            return new \WP_Error('validation', 'この申請の種類は現在申請できません。');
        }

        if ($approval_id !== null) {
            $row = ApprovalRepository::find_owned($approval_id, $user_id);
            if ($row === null) {
                return new \WP_Error('not_found', '申請が見つかりません。');
            }
            if ((string) $row['status'] !== ApprovalStateMachine::DRAFT) {
                return new \WP_Error('invalid_status', 'この申請はすでに提出されているため、下書きとして保存できません。');
            }
        }

        $result = ApprovalFormDefinition::validate($type['form_key'], $input, false, self::form_context($user_id));
        if (!$result['ok']) {
            return new \WP_Error('validation', '入力内容を確認してください。', ['errors' => $result['errors']]);
        }

        if ($approval_id === null) {
            $id = ApprovalRepository::create_draft($user_id, $type_id, $result['meta']);
            return $id !== null ? ['id' => $id] : new \WP_Error('db_error', '保存に失敗しました。もう一度お試しください。');
        }
        return ApprovalRepository::update_draft($approval_id, $type_id, $result['meta'])
            ? ['id' => $approval_id]
            : new \WP_Error('db_error', '保存に失敗しました。もう一度お試しください。');
    }

    /** @return true|\WP_Error */
    public static function delete_draft(int $user_id, int $approval_id)
    {
        $row = ApprovalRepository::find_owned($approval_id, $user_id);
        if ($row === null) {
            return new \WP_Error('not_found', '申請が見つかりません。');
        }
        if ((string) $row['status'] !== ApprovalStateMachine::DRAFT || $row['submitted_at'] !== null) {
            return new \WP_Error('invalid_status', '提出したことのある申請は削除できません（取り下げてください）。');
        }
        return ApprovalRepository::delete_draft($approval_id, $user_id)
            ? true
            : new \WP_Error('db_error', '削除に失敗しました。もう一度お試しください。');
    }
}
