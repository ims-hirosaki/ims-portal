<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * システム管理者のアカウントを、システム管理者以外から守る判定（修正管理表 A2）。
 *
 * 人事管理担当者に社員の編集・追加・権限グループの変更を任せる（2026-12-21 ユーザー確認済み）。
 * WordPress は単一サイトだと「ユーザーを編集できる人は管理者も編集できる」ので、
 * 次の2点をここで決め、AccountProtection がフックで当てる。
 *  ・管理者アカウントの編集・削除・権限変更は、システム管理者だけ。
 *  ・システム管理者でない人が選べる権限グループは、一般社員・承認者・人事管理担当者だけ
 *    （「システム管理者」や WordPress 標準の投稿者などは選べない）。
 *
 * WordPress に触れない純粋関数。
 */
final class AccountProtectionRules
{
    /** 管理者アカウントに対して、システム管理者以外には許さない操作（WordPress のメタ権限名） */
    public const PROTECTED_META_CAPS = ['edit_user', 'delete_user', 'remove_user', 'promote_user'];

    /** システム管理者でない人が付け外しできる権限グループ */
    public const ASSIGNABLE_ROLES = ['general_staff', 'approver', 'hr_admin'];

    /**
     * この操作を止めるか。
     *
     * @param string $meta_cap          確かめている権限（例：'edit_user'）
     * @param bool   $operator_is_admin 操作する人がシステム管理者か
     * @param bool   $target_is_admin   相手のアカウントがシステム管理者か
     */
    public static function denies(string $meta_cap, bool $operator_is_admin, bool $target_is_admin): bool
    {
        return in_array($meta_cap, self::PROTECTED_META_CAPS, true) && $target_is_admin && !$operator_is_admin;
    }

    /**
     * 新しく追加する社員の権限グループの初期値。WordPress の既定（多くは「購読者」）を
     * その人が選べないときは「一般社員」にする（人事の新規追加画面で、先頭の「人事管理担当者」が
     * 選ばれたままにならないように）。選べるならそのまま。
     *
     * @param array<int,string> $selectable_roles その人が選べる権限グループ
     */
    public static function default_role(string $wp_default, array $selectable_roles): string
    {
        return in_array($wp_default, $selectable_roles, true) ? $wp_default : 'general_staff';
    }

    /**
     * 選べる権限グループに絞る。システム管理者はそのまま。順番は元のまま。
     *
     * @param array<string,mixed> $roles ロール名 => ロール情報（WordPress の editable_roles）
     * @return array<string,mixed>
     */
    public static function editable_roles(array $roles, bool $operator_is_admin): array
    {
        if ($operator_is_admin) {
            return $roles;
        }
        return array_filter(
            $roles,
            static fn ($key): bool => in_array((string) $key, self::ASSIGNABLE_ROLES, true),
            ARRAY_FILTER_USE_KEY
        );
    }
}
