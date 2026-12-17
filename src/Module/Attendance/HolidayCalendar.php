<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * その日が「出勤日／所定休日／法定休日」のどれにあたるかの判定（03 §2.4。Phase 5j-1。ユーザー確認済み）。
 *
 * DB/WPに触れない純粋関数だけを置く。設定の読み書きは HolidaySettings。
 * 曜日は PHP の date('w') と同じ 0=日曜〜6=土曜 の整数で扱う。
 *
 * ・法定休日の曜日（会社全体で1つ）にあたれば法定休日。所定休日の設定より優先する。
 * ・それ以外で所定休日の曜日にあたれば所定休日。
 * ・どちらでもなければ出勤日。
 * 05 の有給休暇申請は「法定休日を含む申請を受け付けない」判定にこれを使う（所定休日は有給を使える）。
 */
final class HolidayCalendar
{
    public const WORKDAY   = 'workday';
    public const SCHEDULED = 'scheduled';
    public const LEGAL     = 'legal';

    public const WEEKDAY_LABELS = ['日', '月', '火', '水', '木', '金', '土'];

    public const KIND_LABELS = [
        self::WORKDAY   => '出勤日',
        self::SCHEDULED => '所定休日',
        self::LEGAL     => '法定休日',
    ];

    /** 'YYYY-MM-DD' の曜日（0=日〜6=土）。日付として正しくなければ null。 */
    public static function weekday(string $date): ?int
    {
        $d = self::parse_date($date);
        return $d === null ? null : (int) $d->format('w');
    }

    /**
     * その日の区分。日付が正しくなければ出勤日として扱う（休日扱いで誤って止めない）。
     *
     * @param array<int, int> $scheduled_weekdays
     */
    public static function kind(string $date, ?int $legal_weekday, array $scheduled_weekdays): string
    {
        $w = self::weekday($date);
        if ($w === null) {
            return self::WORKDAY;
        }
        if ($legal_weekday !== null && $w === $legal_weekday) {
            return self::LEGAL;
        }
        return in_array($w, $scheduled_weekdays, true) ? self::SCHEDULED : self::WORKDAY;
    }

    /**
     * 期間（両端を含む）のうち、法定休日にあたる日の一覧。期間が不正・逆順なら空配列。
     *
     * @return array<int, string>
     */
    public static function legal_dates_between(string $from, string $to, ?int $legal_weekday): array
    {
        $start = self::parse_date($from);
        $end   = self::parse_date($to);
        if ($legal_weekday === null || $start === null || $end === null || $start > $end) {
            return [];
        }
        $dates = [];
        for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
            if ((int) $d->format('w') === $legal_weekday) {
                $dates[] = $d->format('Y-m-d');
            }
        }
        return $dates;
    }

    /** 曜日1つの正規化。0〜6 の数字以外（''・'none'・範囲外）は null（＝設定しない）。 */
    public static function normalize_weekday(mixed $value): ?int
    {
        if (is_int($value)) {
            return ($value >= 0 && $value <= 6) ? $value : null;
        }
        if (is_string($value) && preg_match('/^[0-6]$/', $value)) {
            return (int) $value;
        }
        return null;
    }

    /**
     * 曜日の一覧の正規化：0〜6 だけを残し、重複を除き、昇順にする。法定休日の曜日は取り除く。
     *
     * @return array<int, int>
     */
    public static function normalize_weekdays(mixed $values, ?int $legal_weekday): array
    {
        if (!is_array($values)) {
            return [];
        }
        $out = [];
        foreach ($values as $v) {
            $w = self::normalize_weekday($v);
            if ($w !== null && $w !== $legal_weekday) {
                $out[$w] = $w;
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** 曜日の一覧を「土・日」のような表示にする。空なら「なし」。 */
    public static function weekdays_label(array $weekdays): string
    {
        if ($weekdays === []) {
            return 'なし';
        }
        return implode('・', array_map(static fn (int $w): string => self::WEEKDAY_LABELS[$w] ?? '?', $weekdays));
    }

    private static function parse_date(string $date): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return ($d !== false && $d->format('Y-m-d') === $date) ? $d : null;
    }
}
