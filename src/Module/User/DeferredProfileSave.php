<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員編集画面の業務項目を「エラーが1つもないときだけ」保存するための受け渡し（修正管理表 A7）。
 *
 * WordPress は社員編集画面の保存で、
 *   1. edit_user_profile_update / personal_options_update（ここで保存すると、検証より先に書き込まれる）
 *   2. user_profile_update_errors（検証。エラーがあればここで中断）
 *   3. wp_update_user() → profile_update（エラーが無いときだけ届く）
 * の順に呼ぶ。そこで 1 では「この社員を保存したい」と印を付けるだけにし、3 で印があれば保存する。
 * こうすると、こちらの検証エラーだけでなく WordPress 側のエラー（メールアドレスの重複など）でも
 * 業務項目は何も保存されない。印は 1 リクエストの中だけのもので、CSV 取り込みなど
 * 別の経路の wp_update_user() では保存は走らない。
 *
 * WordPress に触れない純粋なクラス。
 */
final class DeferredProfileSave
{
    /** @var array<int, true> */
    private static array $pending = [];

    /** 保存したい社員に印を付ける（1 の段階）。 */
    public static function mark(int $user_id): void
    {
        if ($user_id > 0) {
            self::$pending[$user_id] = true;
        }
    }

    /** 印があれば外して true（3 の段階）。同じ社員で二度目は false。 */
    public static function take(int $user_id): bool
    {
        if (!isset(self::$pending[$user_id])) {
            return false;
        }
        unset(self::$pending[$user_id]);
        return true;
    }
}
