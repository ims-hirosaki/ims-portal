<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 退職にしてはいけない相手の判定（修正管理表 A8）。
 *
 * 退職にすると即ログアウトされ、二度とログインできなくなる。そのため、
 *  ・自分自身（自分の画面で誤って「退職」を選ぶと、自分を締め出してしまう）
 *  ・最後の1人のシステム管理者（誰も管理画面を操作できなくなる）
 * は、退職ボタン・社員編集の「在籍状況」・社員 CSV 取り込みのどこからも退職にしない。
 *
 * WordPress に触れない純粋関数（判定材料は EmployeeRepository::retire_block_message() が集める）。
 */
final class RetireGuard
{
    public const SELF_MESSAGE = '自分自身を退職にすることはできません。退職の手続きは、別の人事担当者かシステム管理者に依頼してください。';

    public const LAST_ADMIN_MESSAGE = 'この人は最後の1人のシステム管理者のため、退職にできません。先に別の人をシステム管理者にしてください。';

    /**
     * 退職にしてはいけない理由。退職にしてよければ null。
     *
     * @param bool $is_self       退職にする相手が、操作している本人か
     * @param bool $target_is_admin 相手がシステム管理者か
     * @param int  $active_admins 在籍中（退職でない）のシステム管理者の人数（相手を含む）
     */
    public static function error(bool $is_self, bool $target_is_admin, int $active_admins): ?string
    {
        if ($is_self) {
            return self::SELF_MESSAGE;
        }
        if ($target_is_admin && $active_admins <= 1) {
            return self::LAST_ADMIN_MESSAGE;
        }
        return null;
    }
}
