<?php

declare(strict_types=1);

namespace IMS\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ログイン後に戻る画面（redirect_to）と、ログイン画面に回した理由（reason）の扱い
 * （00_portal.md §4.1。修正管理表 A29）。
 *
 * sanitize()・reason_message() は純粋関数（DB/WordPressに触れない）。
 * 戻り先は URL で受け取る値なので、必ず sanitize() を通してから使う。
 */
final class LoginReturn
{
    public const PARAM         = 'redirect_to';
    public const REASON_PARAM  = 'reason';
    public const RETIRED       = 'retired';
    public const TIMEOUT       = 'timeout';

    private const MAX_LENGTH = 2000;

    /**
     * 戻り先として使ってよい URL だけを返す。使えないものは ''（＝ダッシュボードへ）。
     * 許すのは同じサイトの /portal/ 配下だけ（ログイン画面自体は除く）。
     *
     * @param string $portal_url home_url('/portal/')
     */
    public static function sanitize(string $url, string $portal_url): string
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || !preg_match('/\A[\x21-\x7E]+\z/', $url) || strpbrk($url, "\\<>\"'") !== false) {
            return '';
        }
        if (!str_starts_with($url, $portal_url)) {
            return '';
        }
        $path = (string) preg_replace('/[?#].*\z/', '', substr($url, strlen($portal_url)));
        // 「/portal/../」のように外へ出る書き方（%2e も同じ意味になる）は使わせない
        $path = rawurldecode($path);
        if (str_contains($path, '..') || preg_match('#\A/*login(/|\z)#i', $path)) {
            return '';
        }
        return $url;
    }

    /** ログイン画面に出す理由の文。知らない値は ''。 */
    public static function reason_message(string $reason): string
    {
        return match ($reason) {
            self::RETIRED => 'このアカウントは無効化されています。',
            self::TIMEOUT => 'ログインの有効期限が切れました。もう一度ログインしてください。',
            default       => '',
        };
    }

    /** リクエスト（URL またはフォーム）で受け取った戻り先。使えないものは ''。 */
    public static function from_request(): string
    {
        $raw = $_POST[self::PARAM] ?? $_GET[self::PARAM] ?? '';
        return is_string($raw) ? self::sanitize((string) wp_unslash($raw), home_url('/portal/')) : '';
    }

    /** ログイン後に開く URL（戻り先が無ければダッシュボード）。 */
    public static function destination(string $return_url): string
    {
        $url = self::sanitize($return_url, home_url('/portal/'));
        return $url !== '' ? $url : home_url('/portal/');
    }

    /**
     * ログイン画面の URL。戻り先があれば付ける。
     *
     * @param array<string, string> $args 追加のパラメータ（エンコード前の値）
     */
    public static function login_url(string $return_url, array $args = []): string
    {
        if ($return_url !== '') {
            $args[self::PARAM] = $return_url;
        }
        return add_query_arg(array_map('rawurlencode', $args), home_url('/portal/login/'));
    }
}
