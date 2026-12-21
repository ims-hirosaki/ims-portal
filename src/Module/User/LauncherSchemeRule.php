<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 外部ツールランチャーの「デスクトップアプリ起動URL」に保存・表示してよい値か（修正管理表 A9）。
 *
 * 以前は「英字://」で始まるかしか見ておらず、「javascript://…」も保存できた。ポータルはこの値を
 * 隠し iframe に読み込ませるため、マスタを触れる人が登録すると、管理者がランチャーを押したときに
 * 任意のプログラムが管理者の権限で動き、乗っ取りにつながる。
 *
 * 独自のアプリも登録できるよう（2026-12-21 ユーザー確認）、許可リストではなく
 *  ・形の決まり：「英字で始まる名前:」＋空白・引用符・山かっこ等を含まない 100 文字以内
 *  ・危険と分かっている形式の拒否：スクリプトが動く・ファイルや画面を読む・Windows で悪用例のあるもの
 *  ・http / https は「リンク先URL」の欄に入れてもらう（ここに入れても意味が無く、隠し枠で他サイトを開くだけ）
 * で判定する。保存（LauncherRepository）と表示（LauncherBar）の両方で使う。
 *
 * WordPress に触れない純粋関数。
 */
final class LauncherSchemeRule
{
    public const MAX_LENGTH = 100;

    /** 拒否する形式（小文字・コロン無し） */
    public const BLOCKED_SCHEMES = [
        // スクリプトが動く・中身を直接読み込む
        'javascript', 'vbscript', 'livescript', 'data', 'blob', 'filesystem',
        // 端末内のファイルやブラウザ内部の画面
        'file', 'about', 'view-source', 'chrome', 'chrome-extension', 'edge', 'resource', 'moz-extension', 'jar',
        // Windows で悪用例のあるもの
        'ms-msdt', 'search-ms', 'search', 'ms-cxh', 'ms-cxh-full', 'ms-officecmd', 'ms-appinstaller',
        'ms-settings', 'shell', 'hcp', 'its', 'mk', 'ms-its',
    ];

    /** 画面に出す理由。保存してよければ null。 */
    public static function error(string $value): ?string
    {
        if ($value === '' || strlen($value) > self::MAX_LENGTH) {
            return 'デスクトップアプリ起動URL（例：msteams://）を 100 文字以内で入力してください。';
        }
        if (!preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):[^\s"\'<>`\\\\]*$/', $value, $m)) {
            return 'デスクトップアプリ起動URLの形が正しくありません。「アプリの名前:」で始まり、空白や引用符を含まない形で入力してください（例：msteams://）。';
        }
        $scheme = strtolower($m[1]);
        if ($scheme === 'http' || $scheme === 'https') {
            return 'Web のアドレス（http:// や https://）は、デスクトップアプリ起動URLではなく「リンク先URL」の欄に入れてください。';
        }
        if (in_array($scheme, self::BLOCKED_SCHEMES, true)) {
            return sprintf('「%s:」で始まるアドレスは、安全のため登録できません。', $scheme);
        }
        return null;
    }

    public static function is_allowed(string $value): bool
    {
        return self::error($value) === null;
    }
}
