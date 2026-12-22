<?php

declare(strict_types=1);

namespace IMS\Module\User\Auth;

use IMS\Core\LoginReturn;
use IMS\Support\Crypto;
use IMS\Support\Google\OAuthClient;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Google アカウントログイン（OAuth 2.0）の業務オーケストレーション
 * （01_user_management.md §3.1 ①）。
 *
 * フロー：
 *   1. /portal/login/?ims_oauth=start → 同意画面へリダイレクト（state発行。ログイン後の戻り先も state と一緒に控える。始めたブラウザの Cookie に合言葉を入れる）
 *   2. Google → redirect_uri（= /portal/login/）に code & state で戻る
 *   3. state検証（始めたブラウザと同じかも確かめる。OAuthState）→ コード交換 → userinfo取得
 *   4. ドメイン検証（メールの末尾と、Google から返る会社のドメイン hd の両方が許可ドメイン）
 *   5. user_email で WordPress ユーザーを突合
 *   6. auth_type が google_sso であることを検証（違えば拒否）
 *   7. 退職者でないことを検証 → wp_set_auth_cookie でセッション発行 → 元の画面（無ければ /portal/）へ
 */
final class GoogleOAuth
{
    public const OPTION = 'ims_google_oauth';
    private const STATE_TRANSIENT_PREFIX = 'ims_oauth_state_';
    private const BROWSER_COOKIE = 'ims_oauth_browser';
    private const STATE_TTL = 300; // 5分有効

    /**
     * 設定を取得（client_secret は復号する）。
     * @return array{enabled:bool, client_id:string, client_secret:string, allowed_domain:string}
     */
    public static function config(): array
    {
        $opt = get_option(self::OPTION, []);
        return [
            'enabled'        => !empty($opt['enabled']),
            'client_id'      => (string) ($opt['client_id'] ?? ''),
            'client_secret'  => Crypto::decrypt((string) ($opt['client_secret_enc'] ?? '')),
            'allowed_domain' => GoogleDomain::normalize((string) ($opt['allowed_domain'] ?? '')),
        ];
    }

    /** 許可ドメイン（認証設定の値。社員編集・CSV 取り込みのチェックもこれを使う。A49） */
    public static function allowed_domain(): string
    {
        return self::config()['allowed_domain'];
    }

    public static function is_configured(): bool
    {
        $c = self::config();
        return $c['enabled'] && $c['client_id'] !== '' && $c['client_secret'] !== '';
    }

    /** 同意画面リダイレクトURLとトークン交換で共通に使う redirect_uri */
    public static function redirect_uri(): string
    {
        return home_url('/portal/login/');
    }

    public static function start_url(string $return_url = ''): string
    {
        return LoginReturn::login_url($return_url, ['ims_oauth' => 'start']);
    }

    // ── ①→② 起点：同意画面へ ────────────────────────────

    public static function start(): void
    {
        $return_url = LoginReturn::from_request();
        if (!self::is_configured()) {
            self::fail('未設定です。管理者にお問い合わせください。', $return_url);
        }
        $config = self::config();

        $state       = wp_generate_password(32, false);
        $browser_key = self::browser_key();
        if (!OAuthState::is_browser_key($browser_key)) {
            $browser_key = wp_generate_password(32, false);
        }
        self::set_browser_cookie($browser_key, time() + self::STATE_TTL);
        set_transient(self::STATE_TRANSIENT_PREFIX . $state, OAuthState::payload($return_url, $browser_key), self::STATE_TTL);
        nocache_headers();

        $url = OAuthClient::build_auth_url(
            $config['client_id'],
            self::redirect_uri(),
            $state,
            $config['allowed_domain']
        );
        wp_redirect($url); // 外部（Google）へのリダイレクトのため wp_safe_redirect は使わない
        exit;
    }

    // ── ②→⑦ コールバック処理 ───────────────────────────

    public static function handle_callback(): void
    {
        $code  = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';

        $saved = $state !== '' ? get_transient(self::STATE_TRANSIENT_PREFIX . $state) : false;
        // state 検証（CSRF対策）。このブラウザで始めたログインでなければ、控えた内容も一切使わない。
        if (!OAuthState::matches($saved, self::browser_key())) {
            self::fail('認証セッションが無効です。もう一度お試しください。');
        }
        delete_transient(self::STATE_TRANSIENT_PREFIX . $state);
        $return_url = (string) ($saved['return_url'] ?? '');

        // Google 側でエラー（同意拒否等）。error は WordPress 本体が消すことがあるので、code が無いことでも見分ける。
        if (isset($_GET['error']) || !isset($_GET['code'])) {
            self::fail('Google認証がキャンセルされました。', $return_url);
        }

        if ($code === '') {
            self::fail('認可コードが取得できませんでした。', $return_url);
        }

        $config = self::config();

        // コード → トークン
        $token = OAuthClient::exchange_code($config['client_id'], $config['client_secret'], $code, self::redirect_uri());
        if (is_wp_error($token)) {
            self::fail('トークンの取得に失敗しました。', $return_url);
        }

        // トークン → ユーザー情報
        $info = OAuthClient::fetch_userinfo((string) $token['access_token']);
        if (is_wp_error($info)) {
            self::fail('ユーザー情報の取得に失敗しました。', $return_url);
        }

        $email    = strtolower(sanitize_email((string) ($info['email'] ?? '')));
        $verified = !empty($info['email_verified']);

        if ($email === '' || !$verified) {
            self::fail('メールアドレスが確認できませんでした。', $return_url);
        }

        // ドメイン制限（サーバーサイド検証）
        if (!GoogleDomain::matches($email, $config['allowed_domain'])) {
            self::fail('許可されていないドメインのアカウントです。', $return_url);
        }

        // 会社の Google Workspace のアカウントか。メールの末尾だけでは、会社のメールアドレスで作った個人アカウントと区別できない。
        $hosted_domain = (string) ($info['hd'] ?? '');
        if (!GoogleDomain::is_hosted_by($hosted_domain, $config['allowed_domain'])) {
            // 設定と会社のドメインが違うときに原因が分かるよう、返ってきたドメインだけを記録する（メールは残さない）
            error_log(sprintf('[ims-portal] Google ログインを拒否：会社のドメイン（hd）が「%s」（許可ドメインは「%s」）', sanitize_text_field($hosted_domain), $config['allowed_domain']));
            self::fail('会社の Google アカウントであることを確認できませんでした。会社から配られた Google アカウントでログインしてください。', $return_url);
        }

        // WordPress ユーザー突合
        $user = get_user_by('email', $email);
        if (!$user) {
            self::fail('このアカウントに対応する社員が登録されていません。', $return_url);
        }

        // auth_type 検証
        if (get_user_meta($user->ID, 'auth_type', true) !== 'google_sso') {
            self::fail('このアカウントは Google ログインの対象ではありません。ID・パスワードでログインしてください。', $return_url);
        }

        // 退職者拒否
        if (get_user_meta($user->ID, 'employment_status', true) === '退職') {
            self::fail('このアカウントは無効化されています。', $return_url);
        }

        // セッション発行
        self::set_browser_cookie('', time() - YEAR_IN_SECONDS);
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, true);
        do_action('wp_login', $user->user_login, $user);

        wp_safe_redirect(LoginReturn::destination($return_url));
        exit;
    }

    /** このブラウザの合言葉（Cookie）。無ければ ''。 */
    private static function browser_key(): string
    {
        $raw = $_COOKIE[self::BROWSER_COOKIE] ?? '';
        return is_string($raw) ? (string) wp_unslash($raw) : '';
    }

    private static function set_browser_cookie(string $value, int $expires): void
    {
        setcookie(self::BROWSER_COOKIE, $value, [
            'expires'  => $expires,
            'path'     => COOKIEPATH ?: '/',
            'domain'   => (string) COOKIE_DOMAIN,
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax', // Google から戻ってくるときに送られるよう Strict にはしない
        ]);
    }

    private static function fail(string $message, string $return_url = ''): void
    {
        wp_safe_redirect(LoginReturn::login_url($return_url, ['auth_error' => $message]));
        exit;
    }
}
