<?php

declare(strict_types=1);

namespace IMS\Support\Google;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 利用者が入力した文字を、Google Chat の特別な書き方として扱われない形にする（修正管理表 A34）。純粋関数。
 *
 * Chat の本文では「<users/all>」が全員の呼び出し、「<URL|文字>」が文字だけを見せるリンク、* _ ~ ` が飾りになる。
 * 見た目がほぼ同じ全角の記号に置き換えるので、読む人には内容がそのまま伝わる。
 * 本文を組み立てる側（こちらが書いた文と URL）には使わない。
 */
final class ChatText
{
    /** 改行を残して置き換える（コメントなど、複数行のもの）。 */
    public static function escape(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // 見えない制御文字と、文字の並びを逆にする文字は取り除く
        $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text) ?? '';
        $text = str_replace(['<', '>'], ['＜', '＞'], $text);
        // 英数字にはさまれた記号（taro_yamada@…、3*4 など）は飾りにならないので、そのまま残す
        return preg_replace_callback(
            '/(?<![A-Za-z0-9])[*_~`]|[*_~`](?![A-Za-z0-9])/u',
            static fn(array $m): string => ['*' => '＊', '_' => '＿', '~' => '～', '`' => '｀'][$m[0]],
            $text
        ) ?? '';
    }

    /** 1行にまとめて置き換える（名前・要約など）。改行で、こちらが書いた行に見せかけられないようにする。 */
    public static function line(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', self::escape($text)) ?? '');
    }
}
