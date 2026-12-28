<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 事業の表示カラーの上に載せる文字の色を決める純粋ロジック（03 §2.3・§4.1「事業カラー」。5ab-13）。
 * DB/WordPressに触れない。
 *
 * 事業マスタの text_color が空（自動）なら、白と濃色のうち背景との明るさの差が大きいほうを使う。
 * 指定があればその色をそのまま使う。明るさの差は WCAG 2.x のコントラスト比で測る。
 */
final class BusinessTextColor
{
    public const LIGHT = '#FFFFFF';
    public const DARK  = '#23221E'; // ims-tokens.css の --ink と同じ

    /** これを下回る組み合わせは「見づらい」と画面で知らせる（保存は止めない）。 */
    private const LOW_CONTRAST = 3.0;

    /** 実際に使う文字の色。$text が空・形式違いなら自動で決める。 */
    public static function resolve(string $background, ?string $text): string
    {
        if ($text !== null && self::is_hex($text)) {
            return strtoupper($text);
        }
        if (!self::is_hex($background)) {
            return self::LIGHT; // 従来の表示と同じ
        }
        return self::contrast($background, self::LIGHT) >= self::contrast($background, self::DARK) ? self::LIGHT : self::DARK;
    }

    /** 背景と文字の明るさの差が小さく、見づらい組み合わせか。 */
    public static function is_hard_to_read(string $background, string $text): bool
    {
        return self::contrast($background, $text) < self::LOW_CONTRAST;
    }

    /** 背景より文字のほうが暗いか（暗い文字には影を付けない）。 */
    public static function is_darker_than_background(string $background, string $text): bool
    {
        return self::luminance($text) < self::luminance($background);
    }

    public static function is_hex(string $color): bool
    {
        return preg_match('/\A#[0-9A-Fa-f]{6}\z/', $color) === 1;
    }

    private static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** 相対輝度（0＝黒〜1＝白）。形式違いは黒として扱う。 */
    private static function luminance(string $color): float
    {
        if (!self::is_hex($color)) {
            return 0.0;
        }
        $channels = array_map(static function (string $hex): float {
            $v = hexdec($hex) / 255;
            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));
        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
