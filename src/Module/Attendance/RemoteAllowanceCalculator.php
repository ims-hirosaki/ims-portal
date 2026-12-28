<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

/**
 * 在宅ワーク手当の日額の判定（03 §2.5・§3.6）。DB/WPに触れない純粋関数。
 * 日額は全社共通で、月度ごとに決まる（適用開始の月度から次の変更の前の月度まで）。
 */
final class RemoteAllowanceCalculator
{
    /** 日額の入力（円・整数。全角数字とカンマは直して受け取る。0円も可）。正しくなければ null。 */
    public static function parse_amount(string $raw): ?int
    {
        $raw = str_replace(',', '', trim(mb_convert_kana($raw, 'as')));
        return preg_match('/^\d{1,6}$/', $raw) ? (int) $raw : null;
    }

    /** 適用開始の月度 'YYYY-MM'。正しくなければ null。 */
    public static function parse_month(string $raw): ?string
    {
        $raw = trim($raw);
        return preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $raw) ? $raw : null;
    }

    /**
     * 月度 $year_month に使う日額。適用開始がその月度以前で最も新しいもの（同じ月度なら後から登録したもの）。
     * 該当が無ければ null（未設定）。
     *
     * @param array<int, array<string, mixed>> $history id・full_amount・half_amount・apply_from。順不同
     * @return array{full:int, half:int}|null
     */
    public static function rates_for_month(array $history, string $year_month): ?array
    {
        $best = null;
        foreach ($history as $row) {
            if ((string) $row['apply_from'] > $year_month) {
                continue;
            }
            if ($best === null || [(string) $row['apply_from'], (int) $row['id']] > [(string) $best['apply_from'], (int) $best['id']]) {
                $best = $row;
            }
        }
        return $best === null ? null : ['full' => (int) $best['full_amount'], 'half' => (int) $best['half_amount']];
    }

    /**
     * 月度 $year_month より後に始まる、登録済みの日額（適用開始の早い順。同じ月度は後から登録したものだけ）。
     *
     * @param array<int, array<string, mixed>> $history
     * @return array<string, array{full:int, half:int}> 適用開始の月度 => 日額
     */
    public static function upcoming(array $history, string $year_month): array
    {
        $months = [];
        foreach ($history as $row) {
            if ((string) $row['apply_from'] > $year_month) {
                $months[(string) $row['apply_from']] = true;
            }
        }
        ksort($months);
        $out = [];
        foreach (array_keys($months) as $month) {
            $out[(string) $month] = self::rates_for_month($history, (string) $month);
        }
        return $out;
    }
}
