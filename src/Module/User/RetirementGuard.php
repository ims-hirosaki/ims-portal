<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 退職にしてはいけないアカウントの判定（修正管理表 A8）。
 *
 * 退職者一覧の「退職処理」ボタンは自分自身を止めていたが、社員編集画面の「在籍状況」と
 * 社員CSVの取り込みでは止めておらず、管理者が自分を退職にすると即ログアウトされ、
 * 二度とログインできなくなっていた。最後の1人のシステム管理者を退職にした場合も、
 * 誰も管理画面を操作できなくなる。そこで、どの経路でも次の2つを止める。
 *  ・操作している本人を退職にする
 *  ・在籍中のシステム管理者がほかにいないのに、システム管理者を退職にする
 *
 * WordPress に触れない純粋関数（判定材料は呼び出し側で集める）。
 */
final class RetirementGuard
{
    public const SELF_MESSAGE =
        '自分自身を「退職」にはできません。退職にする場合は、ほかのシステム管理者か人事管理担当者に操作してもらってください。';

    public const LAST_ADMIN_MESSAGE =
        'このアカウントは、在籍中の最後のシステム管理者です。「退職」にすると管理画面を操作できる人がいなくなるため、先にほかのシステム管理者を用意してください。';

    /**
     * 退職にしてはいけない理由。退職にしてよければ null。
     * 「在籍状況が退職以外 → 退職」に変わるときだけ呼ぶ（もともと退職の人の保存は止めない）。
     *
     * @param bool $is_self               退職にする相手が、操作している本人か
     * @param bool $target_is_admin       退職にする相手がシステム管理者か
     * @param int  $other_active_admins   相手を除いた、在籍中（退職以外）のシステム管理者の人数
     */
    public static function block_reason(bool $is_self, bool $target_is_admin, int $other_active_admins): ?string
    {
        if ($is_self) {
            return self::SELF_MESSAGE;
        }
        if ($target_is_admin && $other_active_admins <= 0) {
            return self::LAST_ADMIN_MESSAGE;
        }
        return null;
    }
}
