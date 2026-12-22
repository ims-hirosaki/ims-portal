<?php

declare(strict_types=1);

namespace IMS\Module\User\Csv;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員CSV取り込みで、触ってはいけないアカウントを止める判定（修正管理表 A1）。
 *
 * 社員番号が一致すれば既存社員を上書きするため、管理者でない人（人事担当）が
 * 管理者の社員番号で自分のメールアドレスを書いた行を取り込むと、管理者のメールが
 * 書き換わり「パスワードをお忘れの方」から乗っ取れてしまう。在籍状況を「退職」に
 * すれば締め出しもできる。そこで、取り込む相手が管理者で、操作する人が管理者で
 * ないときは、その行をエラーとして飛ばす。
 *
 * WordPress に触れない純粋関数（判定材料は呼び出し側で集める）。
 */
final class CsvAccountGuard
{
    public const ADMIN_PROTECTED_MESSAGE =
        'この社員番号はシステム管理者のアカウントです。システム管理者のアカウントは、システム管理者以外はCSVで変更できないため、この行は取り込みませんでした。';

    /**
     * 行を取り込んではいけない理由。取り込んでよければ null。
     *
     * @param bool $target_is_admin   社員番号が一致した既存アカウントがシステム管理者か（新規作成なら false）
     * @param bool $operator_is_admin 取り込みを実行している人がシステム管理者か
     */
    public static function protected_account_error(bool $target_is_admin, bool $operator_is_admin): ?string
    {
        if ($target_is_admin && !$operator_is_admin) {
            return self::ADMIN_PROTECTED_MESSAGE;
        }
        return null;
    }

    /**
     * メールアドレスがほかのユーザーのものなら、行を取り込んではいけない理由。取り込んでよければ null（修正管理表 A28）。
     *
     * @param int|null $owner_id  そのメールアドレスを今使っているユーザー（いなければ null）
     * @param int|null $target_id 社員番号が一致した既存アカウント（新規作成なら null）
     */
    public static function email_conflict_error(string $email, ?int $owner_id, ?int $target_id): ?string
    {
        if ($owner_id === null || $owner_id === $target_id) {
            return null;
        }
        return sprintf('メールアドレス「%s」は既に別ユーザーで使用されているため、この行は取り込みませんでした。', $email);
    }
}
