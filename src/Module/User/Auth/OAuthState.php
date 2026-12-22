<?php

declare(strict_types=1);

namespace IMS\Module\User\Auth;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Google ログインの state を、ログインを始めたブラウザと結びつける判定（01 §3.1。修正管理表 A30）。
 *
 * state だけだと「サーバーが発行したものか」しか分からず、他人が始めたログインの続きの URL を踏まされると、
 * その他人のアカウントでログインしてしまう。始めたブラウザの Cookie に入れた合言葉と照合して防ぐ。
 * 合言葉はブラウザごとに1つで、複数のタブで同時に始めても互いに邪魔しない。
 *
 * WordPress に触れない純粋関数。
 */
final class OAuthState
{
    /** ブラウザの合言葉として使える形か（32文字の英数字）。 */
    public static function is_browser_key(string $key): bool
    {
        return preg_match('/\A[A-Za-z0-9]{32}\z/', $key) === 1;
    }

    /**
     * state と一緒にサーバー側に控える内容。合言葉そのものは残さない。
     *
     * @return array{return_url:string, browser:string}
     */
    public static function payload(string $return_url, string $browser_key): array
    {
        return ['return_url' => $return_url, 'browser' => hash('sha256', $browser_key)];
    }

    /** 控えた内容が、このブラウザで始めたログインのものか。 */
    public static function matches(mixed $saved, string $browser_key): bool
    {
        return is_array($saved)
            && is_string($saved['browser'] ?? null)
            && self::is_browser_key($browser_key)
            && hash_equals($saved['browser'], hash('sha256', $browser_key));
    }
}
