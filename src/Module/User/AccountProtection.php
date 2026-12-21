<?php

declare(strict_types=1);

namespace IMS\Module\User;

use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * システム管理者のアカウントを、システム管理者以外から守る（修正管理表 A2）。判定は AccountProtectionRules。
 *
 * ・map_meta_cap：管理者アカウントの編集・削除・権限変更を、システム管理者以外には許さない
 *   （ユーザー編集画面・保存・社員一覧の「編集」リンクがすべてこの判定を通る）。
 * ・editable_roles：システム管理者以外が選べる権限グループを、一般社員・承認者・人事管理担当者に絞る
 *   （WordPress は保存のときもこの一覧で確かめるので、画面を細工しても「システム管理者」にはできない）。
 * ・option_default_role：新規追加の権限グループの初期値を、その人が選べないもの（購読者）なら「一般社員」にする。
 */
final class AccountProtection
{
    public static function init(): void
    {
        add_filter('map_meta_cap', [self::class, 'filter_meta_cap'], 10, 4);
        add_filter('editable_roles', [self::class, 'filter_editable_roles']);
        add_filter('option_default_role', [self::class, 'filter_default_role']);
    }

    /**
     * 社員を追加できる人が操作しているときだけ、新しい社員の権限グループの初期値を、その人が選べるものにする。
     * （ログインしていない人の会員登録などには関わらない。）
     *
     * @param mixed $value
     */
    public static function filter_default_role($value)
    {
        if (!is_user_logged_in() || !current_user_can('create_users') || !function_exists('get_editable_roles')) {
            return $value;
        }
        return AccountProtectionRules::default_role((string) $value, array_keys(get_editable_roles()));
    }

    /**
     * @param array<int,string> $caps
     * @param array<int,mixed>  $args
     * @return array<int,string>
     */
    public static function filter_meta_cap($caps, $cap, $user_id, $args): array
    {
        $caps = (array) $caps;
        // 先に権限名で絞る（下の is_system_admin が has_cap を呼んでも、ここで抜けるので繰り返さない）
        if (!in_array((string) $cap, AccountProtectionRules::PROTECTED_META_CAPS, true) || !isset($args[0])) {
            return $caps;
        }
        $target = (int) $args[0];
        if (AccountProtectionRules::denies(
            (string) $cap,
            UserRepository::is_system_admin((int) $user_id),
            UserRepository::is_system_admin($target)
        )) {
            $caps[] = 'do_not_allow';
        }
        return $caps;
    }

    /**
     * @param array<string,mixed> $roles
     * @return array<string,mixed>
     */
    public static function filter_editable_roles($roles): array
    {
        return AccountProtectionRules::editable_roles(
            (array) $roles,
            UserRepository::is_system_admin(get_current_user_id())
        );
    }
}
