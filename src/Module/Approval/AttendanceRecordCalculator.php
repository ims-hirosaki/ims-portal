<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 遅刻・早退申請と残業申請を勤怠に記録するときの計算（05 §4.1・§4.2。Phase 5k）。DB/WPに触れない純粋関数。
 *
 * ・残業申請 … wp_daily_attendance.overtime_approved = 1、overtime_approved_minutes に申請時間（予定開始〜予定終了）。
 *   同じ日に残業申請が複数決裁されたら時間を足す（取消のときは自分の分だけ引けるよう、足した分を記録に残す）。
 *   実際の労働時間の計算は打刻が正（§3.3「実打刻優先の原則」）。ここで書くのは承認の記録だけ。
 * ・遅刻・早退申請 … wp_daily_attendance.note に「[申請番号N] 遅刻（予定 10:00）」の行を足す。
 *   取消（§4.2「note から対象記録を削除」）で消せるよう、行の先頭に申請番号を付ける。
 */
final class AttendanceRecordCalculator
{
    /** 予定開始〜予定終了の分。終了が開始より前なら日をまたぐ（翌日の終了）。形式が違えば null。 */
    public static function overtime_minutes(string $start, string $end): ?int
    {
        $s = self::minutes($start);
        $e = self::minutes($end);
        if ($s === null || $e === null || $s === $e) {
            return null;
        }
        return $e > $s ? $e - $s : $e + 24 * 60 - $s;
    }

    /**
     * 残業の承認を足したあとの値。
     *
     * @param array<string, mixed>|null $previous その日の wp_daily_attendance の行（無ければ null）
     * @return array{overtime_approved:int, overtime_approved_minutes:int}
     */
    public static function add_overtime(?array $previous, int $minutes): array
    {
        $current = ($previous !== null && (int) ($previous['overtime_approved'] ?? 0) === 1)
            ? (int) ($previous['overtime_approved_minutes'] ?? 0)
            : 0;
        return ['overtime_approved' => 1, 'overtime_approved_minutes' => $current + $minutes];
    }

    /** 遅刻・早退の行の頭（申請番号）。 */
    public static function note_tag(int $approval_id): string
    {
        return '[申請番号' . $approval_id . ']';
    }

    /** 遅刻・早退の記録の1行。 */
    public static function late_early_line(int $approval_id, string $late_early_type, string $expected_time): string
    {
        $label = ApprovalFormDefinition::LATE_EARLY_TYPES[$late_early_type] ?? '遅刻・早退';
        return self::note_tag($approval_id) . ' ' . $label . '（予定 ' . $expected_time . '）';
    }

    /** メモに行を足す。同じ申請番号の行が既にあれば置き換える（二重に書かない）。 */
    public static function append_note(?string $note, int $approval_id, string $line): string
    {
        $lines   = self::remove_lines((string) $note, $approval_id);
        $lines[] = $line;
        return implode("\n", $lines);
    }

    /** メモからその申請番号の行を消す（5l の取消で使う）。何も残らなければ null。 */
    public static function remove_note(?string $note, int $approval_id): ?string
    {
        $lines = self::remove_lines((string) $note, $approval_id);
        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * 決裁を取り消したときに元に戻すための記録（'_rollback_snapshot'。5l で使う）。
     *
     * @param array<string, mixed>|null $previous 書き換える前の wp_daily_attendance の行（無ければ null）
     * @param array<string, int|string|null> $applied 書いた値
     */
    public static function rollback_snapshot(string $type_code, string $date, ?array $previous, array $applied, ?int $added_minutes): string
    {
        return (string) json_encode([
            'version'       => 1,
            'type'          => $type_code,
            'date'          => $date,
            'existed'       => $previous !== null,
            'previous'      => [
                'overtime_approved'         => $previous !== null ? (int) ($previous['overtime_approved'] ?? 0) : 0,
                'overtime_approved_minutes' => ($previous !== null && ($previous['overtime_approved_minutes'] ?? null) !== null) ? (int) $previous['overtime_approved_minutes'] : null,
                'note'                      => $previous !== null ? ($previous['note'] ?? null) : null,
            ],
            'applied'       => $applied,
            'added_minutes' => $added_minutes,
        ], JSON_UNESCAPED_UNICODE);
    }

    /** '2026年12月度' の勤怠が提出済みで記録できないときのメッセージ。 */
    public static function locked_month_message(?string $year_month): ?string
    {
        if ($year_month === null) {
            return null;
        }
        return PaidLeaveCheck::month_label($year_month) . 'の勤怠はすでに提出されているため、この日の申請は受け付けられません。先に勤怠を差し戻してもらってください。';
    }

    /**
     * 管理者取消（5l-2）で残業の承認を元に戻したあとの値。自分が足した分だけ引き、0 以下なら承認なしに戻す。
     * 今の記録が足した分より少ない（決裁のあとで書き換えられた）ときは null（取消を止める）。
     *
     * @param array<string, mixed>|null $current 今の wp_daily_attendance の行
     * @return array{overtime_approved:int, overtime_approved_minutes:?int}|null
     */
    public static function subtract_overtime(?array $current, int $added_minutes): ?array
    {
        if ($current === null || (int) ($current['overtime_approved'] ?? 0) !== 1) {
            return null;
        }
        $now = (int) ($current['overtime_approved_minutes'] ?? 0);
        if ($now < $added_minutes) {
            return null;
        }
        $left = $now - $added_minutes;
        return $left > 0
            ? ['overtime_approved' => 1, 'overtime_approved_minutes' => $left]
            : ['overtime_approved' => 0, 'overtime_approved_minutes' => null];
    }

    /** @return array<int, string> */
    private static function remove_lines(string $note, int $approval_id): array
    {
        $tag = self::note_tag($approval_id);
        return array_values(array_filter(
            preg_split('/\R/u', $note) ?: [],
            static fn (string $l): bool => trim($l) !== '' && !str_starts_with($l, $tag . ' ') && $l !== $tag
        ));
    }

    private static function minutes(string $hhmm): ?int
    {
        if (!preg_match('/^(\d{2}):(\d{2})$/', $hhmm, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        return (int) $m[1] * 60 + (int) $m[2];
    }
}
