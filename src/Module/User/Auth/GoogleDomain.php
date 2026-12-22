<?php

declare(strict_types=1);

namespace IMS\Module\User\Auth;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Google ログインを許可するドメインの判定（修正管理表 A49）。
 *
 * 許可ドメインは認証設定の画面（AdminAuthSettingsPage → GoogleOAuth::config()['allowed_domain']）が正本。
 * ログイン（GoogleOAuth）・社員編集（AdminUserFields）・社員 CSV 取り込み（CsvImporter）の
 * すべてがこの判定を使い、ログインできるドメインと登録できるドメインが食い違わないようにする。
 *
 * WordPress に触れない純粋関数。
 */
final class GoogleDomain
{
    /** 設定が空のときの既定 */
    public const DEFAULT_DOMAIN = 'ims-hirosaki.com';

    /** 設定値を「先頭の @ なし・小文字」にそろえる。空なら既定のドメイン。 */
    public static function normalize(string $raw): string
    {
        $domain = strtolower(trim(ltrim(trim($raw), '@')));
        return $domain !== '' ? $domain : self::DEFAULT_DOMAIN;
    }

    /** 画面に出す形（例：@ims-hirosaki.com） */
    public static function label(string $domain): string
    {
        return '@' . self::normalize($domain);
    }

    /** メールアドレスが許可ドメインのものか（大文字小文字は区別しない。サブドメインは別のドメインとして扱う）。 */
    public static function matches(string $email, string $domain): bool
    {
        return str_ends_with(strtolower(trim($email)), self::label($domain));
    }

    /** Google から返る会社のドメイン（hd。個人のアカウントには付かない）が許可ドメインと同じか（A30）。 */
    public static function is_hosted_by(string $hosted_domain, string $domain): bool
    {
        return strtolower(trim($hosted_domain)) === self::normalize($domain);
    }
}
