<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 外部ツールランチャーの「デスクトップアプリ起動URL」に使ってよい形式の判定（修正管理表 A9）。
 *
 * 以前は「英字://」で始まるかしか確かめておらず、javascript:// のような値も保存できた。
 * ポータルはこの値を画面に読み込ませるため、マスタを触れる人が登録すると、
 * 管理者がランチャーを押したときに任意のプログラムが管理者の権限で動き得た。
 * そこで、許可したアプリの形式（下の一覧）だけを受け付ける。保存のときと、
 * ダッシュボードに出すとき（既に保存されている値）の両方でこの判定を使う。
 *
 * 新しいアプリを使いたくなったら、その形式を ALLOWED に足す（業務担当者と相談のうえ）。
 * WordPress に触れない純粋関数。
 */
final class LauncherSchemeRule
{
    /** 許可する形式 => 画面に出すアプリ名 */
    public const ALLOWED = [
        'msteams' => 'Microsoft Teams',
        'zoommtg' => 'Zoom',
        'zoomus'  => 'Zoom',
        'slack'   => 'Slack',
        'webex'   => 'Webex',
        'line'    => 'LINE',
    ];

    /** DB の列の長さ（VARCHAR(100)） */
    public const MAX_LENGTH = 100;

    /**
     * 登録できない理由。登録できれば null。
     */
    public static function error(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return 'デスクトップアプリ起動URL（例：msteams://）を入力してください。';
        }
        if (mb_strlen($value) > self::MAX_LENGTH) {
            return 'デスクトップアプリ起動URLは' . self::MAX_LENGTH . '文字以内で入力してください。';
        }
        // 「形式名://」で始まり、空白・引用符・山かっこ・円記号を含まないこと
        if (!preg_match('#\A([a-zA-Z][a-zA-Z0-9+.\-]*)://[^\s"\'<>\\\\]*\z#u', $value, $m)) {
            return 'デスクトップアプリ起動URLの形が正しくありません（例：msteams://）。' . self::allowed_label();
        }
        if (!array_key_exists(strtolower($m[1]), self::ALLOWED)) {
            return 'このデスクトップアプリ起動URLは登録できません。' . self::allowed_label();
        }
        return null;
    }

    public static function is_allowed(string $value): bool
    {
        return self::error($value) === null;
    }

    /** 「登録できるのは〜です。」の案内文 */
    public static function allowed_label(): string
    {
        $parts = [];
        foreach (self::ALLOWED as $scheme => $name) {
            $parts[] = $name . '（' . $scheme . '://）';
        }
        return '登録できるのは ' . implode('、', $parts) . ' です。';
    }
}
