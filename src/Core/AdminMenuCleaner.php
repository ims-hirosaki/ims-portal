<?php

declare(strict_types=1);

namespace IMS\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * wp-admin の左メニューから、業務に関係ない WordPress 標準メニューを隠す（00 §4.5）。
 *
 * ・人事（ims_manage_users を持ち、ims_manage_system を持たない）：
 *   このプラグインのメニュー（スラッグが `ims-` で始まるもの）だけを残し、ほかはすべて隠す。
 *   WordPress のダッシュボード（index.php）を開いたときは、残したメニューの先頭へ移す。
 * ・システム管理者（ims_manage_system）：投稿・メディア・固定ページ・コメントだけ隠す。
 *   プラグイン・設定・外観などは更新やセキュリティ確認に使うため残す。
 *
 * メニューを隠すだけで、画面へのアクセス権は変えない（URL を直接開けば表示される）。
 * 判定は純粋関数（audience / slugs_to_remove / landing_slug）に切り出している。
 */
final class AdminMenuCleaner
{
    public const AUDIENCE_NONE   = 'none';
    public const AUDIENCE_HR     = 'hr_admin';
    public const AUDIENCE_SYSTEM = 'system_admin';

    /** このプラグインのメニューのスラッグの頭 */
    private const OWN_PREFIX = 'ims-';

    /** システム管理者から隠す標準メニュー */
    private const SYSTEM_HIDDEN = [
        'edit.php',                 // 投稿
        'upload.php',               // メディア
        'edit.php?post_type=page',  // 固定ページ
        'edit-comments.php',        // コメント
    ];

    public static function init(): void
    {
        // 各モジュールのメニュー登録（優先度 9〜20）と AuthGuard の整理（999）、他のプラグインのメニュー追加の後に動かす
        add_action('admin_menu', [self::class, 'trim_menu'], 9999);
        add_action('load-index.php', [self::class, 'redirect_dashboard']);
    }

    // ---- 純粋関数 --------------------------------------------------------

    /** 権限から、どのメニュー整理を当てるかを決める */
    public static function audience(bool $manage_system, bool $manage_users): string
    {
        if ($manage_system) {
            return self::AUDIENCE_SYSTEM;
        }
        return $manage_users ? self::AUDIENCE_HR : self::AUDIENCE_NONE;
    }

    /**
     * 隠すメニューのスラッグ。
     *
     * @param list<string> $slugs 今の左メニューのスラッグ（区切り線を含む）
     * @return list<string>
     */
    public static function slugs_to_remove(array $slugs, string $audience): array
    {
        $out = [];
        foreach ($slugs as $slug) {
            $slug = (string) $slug;
            if ($slug === '') {
                continue;
            }
            if ($audience === self::AUDIENCE_HR && !self::is_own($slug)) {
                $out[] = $slug;
            } elseif ($audience === self::AUDIENCE_SYSTEM && in_array($slug, self::SYSTEM_HIDDEN, true)) {
                $out[] = $slug;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * 人事が WordPress のダッシュボードを開いたときの移動先（残したメニューの先頭）。
     * 人事以外・移動先が無いときは null（移動しない）。
     *
     * @param list<string> $slugs
     */
    public static function landing_slug(array $slugs, string $audience): ?string
    {
        if ($audience !== self::AUDIENCE_HR) {
            return null;
        }
        foreach ($slugs as $slug) {
            if (self::is_own((string) $slug)) {
                return (string) $slug;
            }
        }
        return null;
    }

    private static function is_own(string $slug): bool
    {
        return strncmp($slug, self::OWN_PREFIX, strlen(self::OWN_PREFIX)) === 0;
    }

    // ---- WordPress との接続 ----------------------------------------------

    public static function trim_menu(): void
    {
        foreach (self::slugs_to_remove(self::current_slugs(), self::current_audience()) as $slug) {
            remove_menu_page($slug);
        }
    }

    public static function redirect_dashboard(): void
    {
        $slug = self::landing_slug(self::current_slugs(), self::current_audience());
        if ($slug === null) {
            return;
        }
        wp_safe_redirect(admin_url('admin.php?page=' . rawurlencode($slug)));
        exit;
    }

    private static function current_audience(): string
    {
        if (!is_user_logged_in()) {
            return self::AUDIENCE_NONE;
        }
        return self::audience(current_user_can('ims_manage_system'), current_user_can('ims_manage_users'));
    }

    /** @return list<string> */
    private static function current_slugs(): array
    {
        global $menu;
        $slugs = [];
        foreach ((array) $menu as $item) {
            if (is_array($item) && isset($item[2])) {
                $slugs[] = (string) $item[2];
            }
        }
        return $slugs;
    }
}
