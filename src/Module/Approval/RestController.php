<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Support\Capabilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 05 の書き込みAPI（REST）。このクラスの責務は HTTP の入出力だけ。業務判断は ApprovalService に置く。
 *
 * 認証：`ims_use_portal` を要求する。申請者はリクエストではなくログインセッションから取る（他人の申請は操作できない）。
 * nonce（wp_rest）は REST 基盤が検証する。
 *
 * 5f-1：POST approval/drafts（下書きの新規保存）・POST approval/drafts/{id}（更新）・DELETE approval/drafts/{id}（削除）。
 * 5f-2：POST approval/submit（新しく提出）・POST approval/drafts/{id}/submit（下書きを提出）。
 * 5h ：POST approval/applications/{id}/decide（承認者の決裁。本文 {action: approve|reject|dismiss, comment, step}）。
 * 5g ：POST approval/applications/{id}/submit（差し戻しの再提出）・POST approval/applications/{id}/withdraw（取り下げ）。
 * 5m-1：POST approval/receipts（経費精算の領収書のアップロード。multipart の file。返す token を申請の receipt_file に入れる）。
 */
final class RestController
{
    private const NAMESPACE = 'ims/v1';

    private const STATUS_MAP = [
        'validation'     => 400,
        'invalid_status' => 409,
        'route'          => 409,
        'not_found'      => 404,
        'forbidden'      => 403,
        'db_error'       => 500,
        'linkage_failed' => 500,
        'linkage_blocked' => 409, // 5j-3：決裁完了の連動先の都合で決裁できない（有給の対象日に別の勤怠フラグ等）
    ];

    public static function init(): void
    {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function register_routes(): void
    {
        register_rest_route(self::NAMESPACE, '/approval/drafts', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_save_draft'],
            'permission_callback' => [self::class, 'can_use'],
        ]);
        register_rest_route(self::NAMESPACE, '/approval/submit', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_submit'],
            'permission_callback' => [self::class, 'can_use'],
        ]);
        register_rest_route(self::NAMESPACE, '/approval/drafts/(?P<id>\d+)/submit', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_submit'],
            'permission_callback' => [self::class, 'can_use'],
        ]);
        register_rest_route(self::NAMESPACE, '/approval/applications/(?P<id>\d+)/submit', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_submit'],
            'permission_callback' => [self::class, 'can_use'],
        ]);
        register_rest_route(self::NAMESPACE, '/approval/applications/(?P<id>\d+)/withdraw', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_withdraw'],
            'permission_callback' => [self::class, 'can_use'],
        ]);
        register_rest_route(self::NAMESPACE, '/approval/applications/(?P<id>\d+)/decide', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_decide'],
            'permission_callback' => [self::class, 'can_use'],
        ]);
        register_rest_route(self::NAMESPACE, '/approval/receipts', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_upload_receipt'],
            'permission_callback' => [self::class, 'can_use'],
        ]);
        register_rest_route(self::NAMESPACE, '/approval/drafts/(?P<id>\d+)', [
            [
                'methods'             => 'POST',
                'callback'            => [self::class, 'handle_save_draft'],
                'permission_callback' => [self::class, 'can_use'],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [self::class, 'handle_delete_draft'],
                'permission_callback' => [self::class, 'can_use'],
            ],
        ]);
    }

    public static function can_use(): bool
    {
        return Capabilities::can_use_portal();
    }

    /** 下書きの保存（id があれば更新）。本文：{approval_type_id, fields:{項目名: 値}} */
    public static function handle_save_draft(\WP_REST_Request $request): \WP_REST_Response
    {
        $p = $request->get_json_params();
        $p = is_array($p) ? $p : [];
        $fields = isset($p['fields']) && is_array($p['fields']) ? $p['fields'] : [];
        $id = $request->get_param('id');

        $result = ApprovalService::save_draft(
            get_current_user_id(),
            (int) ($p['approval_type_id'] ?? 0),
            $fields,
            $id !== null ? (int) $id : null
        );
        return is_wp_error($result) ? self::error($result) : new \WP_REST_Response(['ok' => true, 'id' => $result['id']], 200);
    }

    /** 提出（id があればその下書きを提出）。本文は下書き保存と同じ。 */
    public static function handle_submit(\WP_REST_Request $request): \WP_REST_Response
    {
        $p = $request->get_json_params();
        $p = is_array($p) ? $p : [];
        $fields = isset($p['fields']) && is_array($p['fields']) ? $p['fields'] : [];
        $id = $request->get_param('id');

        $result = ApprovalService::submit(
            get_current_user_id(),
            (int) ($p['approval_type_id'] ?? 0),
            $fields,
            $id !== null ? (int) $id : null
        );
        return is_wp_error($result) ? self::error($result) : new \WP_REST_Response(['ok' => true, 'id' => $result['id']], 200);
    }

    /** 取り下げ。本文：{comment}（任意） */
    public static function handle_withdraw(\WP_REST_Request $request): \WP_REST_Response
    {
        $p = $request->get_json_params();
        $comment = is_array($p) && isset($p['comment']) && is_string($p['comment']) ? $p['comment'] : '';
        $result = ApprovalService::withdraw(get_current_user_id(), (int) $request->get_param('id'), $comment);
        return is_wp_error($result) ? self::error($result) : new \WP_REST_Response(['ok' => true], 200);
    }

    /** 決裁。本文：{action, comment, step（画面を開いたときのステップ）, submitted_at（画面を開いたときの提出日時）} */
    public static function handle_decide(\WP_REST_Request $request): \WP_REST_Response
    {
        $p = $request->get_json_params();
        $p = is_array($p) ? $p : [];
        $result = ApprovalService::decide(
            get_current_user_id(),
            (int) $request->get_param('id'),
            isset($p['action']) && is_string($p['action']) ? $p['action'] : '',
            isset($p['comment']) && is_string($p['comment']) ? $p['comment'] : '',
            (int) ($p['step'] ?? 0),
            isset($p['submitted_at']) && is_string($p['submitted_at']) ? $p['submitted_at'] : '' // 無ければ一致しない＝開き直してもらう
        );
        return is_wp_error($result) ? self::error($result) : new \WP_REST_Response(['ok' => true] + $result, 200);
    }

    /** 領収書のアップロード（5m-1）。保存して token を返す（申請にはまだ付けない）。 */
    public static function handle_upload_receipt(\WP_REST_Request $request): \WP_REST_Response
    {
        $files = $request->get_file_params();
        $file  = isset($files['file']) && is_array($files['file']) ? $files['file'] : ['error' => 4];
        $result = ReceiptStore::upload(get_current_user_id(), $file);
        return is_wp_error($result) ? self::error($result) : new \WP_REST_Response(['ok' => true] + $result, 200);
    }

    public static function handle_delete_draft(\WP_REST_Request $request): \WP_REST_Response
    {
        $result = ApprovalService::delete_draft(get_current_user_id(), (int) $request->get_param('id'));
        return is_wp_error($result) ? self::error($result) : new \WP_REST_Response(['ok' => true], 200);
    }

    private static function error(\WP_Error $e): \WP_REST_Response
    {
        $code = (string) $e->get_error_code();
        $data = $e->get_error_data();
        return new \WP_REST_Response([
            'ok'      => false,
            'code'    => $code,
            'message' => $e->get_error_message(),
            'errors'  => is_array($data) && isset($data['errors']) ? $data['errors'] : (object) [],
        ], self::STATUS_MAP[$code] ?? 400);
    }
}
