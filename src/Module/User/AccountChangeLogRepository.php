<?php

declare(strict_types=1);

namespace IMS\Module\User;

use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ログイン情報の変更履歴を社員ごとに保存する（修正管理表 A1）。
 * 保存先は usermeta `ims_account_change_log`（古い順の配列。追記のみ）。判定は AccountChangeLog。
 */
final class AccountChangeLogRepository
{
    public const META_KEY = 'ims_account_change_log';

    /**
     * 今のメールアドレスと認証方式（比較用）。
     *
     * @return array{email:string,auth_type:string}
     */
    public static function snapshot(int $user_id): array
    {
        clean_user_cache($user_id);
        $user = get_userdata($user_id);
        return [
            'email'     => $user ? (string) $user->user_email : '',
            'auth_type' => UserRepository::get_auth_type($user_id),
        ];
    }

    /**
     * 変更前と今を比べ、変わっていれば履歴に追記する。追記した件数を返す。
     *
     * @param array{email:string,auth_type:string} $before snapshot() で取った変更前
     */
    public static function record_if_changed(int $user_id, array $before, int $operator_id, string $source): int
    {
        $changes = AccountChangeLog::diff($before, self::snapshot($user_id));
        if ($changes === []) {
            return 0;
        }
        update_user_meta(
            $user_id,
            self::META_KEY,
            AccountChangeLog::append(self::all($user_id), $changes, current_time('mysql'), $operator_id, $source)
        );
        return count($changes);
    }

    /**
     * @return array<int,array<string,mixed>> 古い順
     */
    public static function all(int $user_id): array
    {
        $log = get_user_meta($user_id, self::META_KEY, true);
        return is_array($log) ? array_values(array_filter($log, 'is_array')) : [];
    }
}
