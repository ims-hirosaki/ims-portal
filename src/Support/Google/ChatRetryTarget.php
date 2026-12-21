<?php

declare(strict_types=1);

namespace IMS\Support\Google;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Google Chat の再送予約に入れる「どの通知先か」の目印（修正管理表 A20）。
 *
 * 以前は再送の予約（WP-Cron の引数）に通知先のチャットルーム URL をそのまま入れていたため、
 * 再送までの間（約90秒）、URL が暗号化されずにデータベース（wp_options の cron）に残り、
 * その間のバックアップにも平文で入った。「認証情報は暗号化して保存」の決まりに反する。
 * そこで予約には「種類:番号」（例：approval_type:5）だけを入れ、再送の直前に設定から
 * URL を取り直す（取り直しは各モジュールが ims_chat_retry_webhook フィルターで行う）。
 *
 * WordPress に触れない純粋関数。
 */
final class ChatRetryTarget
{
    /** 稟議の通知（申請の種類ごと → 共通の通知先） */
    public const APPROVAL_TYPE = 'approval_type';

    /** 残業時間のずれのアラート（打刻設定の通知先 → 稟議の通知先） */
    public const OVERTIME_DIVERGENCE = 'overtime_divergence';

    public static function make(string $kind, int $id): string
    {
        return $kind . ':' . max(0, $id);
    }

    /**
     * @return array{kind:string, id:int}|null 目印として読めなければ null
     */
    public static function parse(string $target): ?array
    {
        if (!preg_match('/\A([a-z_]+):(\d+)\z/', $target, $m)) {
            return null;
        }
        return ['kind' => $m[1], 'id' => (int) $m[2]];
    }

    /**
     * 以前の形式（URL そのもの）の予約か。修正前に予約され、まだ送られていない分だけが該当する。
     */
    public static function is_legacy_url(string $target): bool
    {
        $lower = strtolower($target);
        return str_starts_with($lower, 'https://') || str_starts_with($lower, 'http://');
    }
}
