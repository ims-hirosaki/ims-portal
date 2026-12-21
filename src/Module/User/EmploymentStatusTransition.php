<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 在籍状況が変わるときに、退職処理・復職処理のどちらを行うかの判定（修正管理表 A10）。
 *
 * 社員編集画面では、退職にすると「全端末のログアウト」「パスワードの無効化」「退職処理日の記録」を行い、
 * 在籍に戻すと退職処理日を消していた。社員CSVでは在籍状況の値を書き換えるだけで、どちらも
 * 行っていなかった。そこで、どの経路でもこの判定を通し、同じ処理を呼ぶ。
 *
 * WordPress に触れない純粋関数。
 */
final class EmploymentStatusTransition
{
    public const RETIRED = '退職';

    public const NONE      = 'none';
    public const RETIRE    = 'retire';
    public const REINSTATE = 'reinstate';

    /**
     * @param string $prev 変更前の在籍状況（未設定は空文字。在籍として扱う）
     * @param string $new  変更後の在籍状況（空文字は「変えない」。CSV の空欄）
     * @return string NONE / RETIRE / REINSTATE
     */
    public static function action(string $prev, string $new): string
    {
        if ($new === '') {
            return self::NONE;
        }
        $was_retired = $prev === self::RETIRED;
        $is_retired  = $new === self::RETIRED;
        if ($is_retired && !$was_retired) {
            return self::RETIRE;
        }
        if (!$is_retired && $was_retired) {
            return self::REINSTATE;
        }
        return self::NONE;
    }
}
