<?php

declare(strict_types=1);

namespace IMS\Module\Timecard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 打刻の修正・追加で入れてよい日時の範囲（修正管理表 A6。2026-12-21 ユーザー確認済み）。
 *
 * 対象日（work_date）の打刻として入れられるのは「対象日 0:00 から 翌日 12:00 まで、かつ今より前」。
 *  ・翌日の正午まで：夜勤明けの退勤・残業（例：12/10 22時出勤 → 12/11 9:05 退勤）は入れられ、
 *    日付を翌日に打ち間違えた「12/11 18:00」などは止まる。
 *  ・日付の境界（date_boundary_hour）を正午より遅くしている場合は、境界の時刻までにする
 *    （境界より前の出勤は前の日の打刻になるため）。
 *  ・今より後：先の日の出勤や、勤務中に今日の退勤を先に入れるのを止める。
 * 修正（PunchService::correct_punch）と追加（add_missing_punch）の両方、すべての操作者に使う。
 *
 * 時刻はサイトの時刻を UTC として読んだ timestamp（current_time('timestamp') と同じ基準）。
 * WordPress に触れない純粋関数。
 */
final class PunchDatetimeRange
{
    /** 翌日の何時まで認めるか */
    public const NEXT_DAY_LIMIT_HOUR = 12;

    /**
     * 範囲外なら理由のコード（'out_of_range' / 'future'）、範囲内なら null。
     *
     * @param string $work_date     対象日 'Y-m-d'
     * @param int    $ts            入れようとしている日時
     * @param int    $now_ts        今
     * @param int    $boundary_hour 日付の境界（Settings::date_boundary_hour()）
     */
    public static function error(string $work_date, int $ts, int $now_ts, int $boundary_hour = 0): ?string
    {
        [$from, $to] = self::bounds($work_date, $boundary_hour);
        if ($from === null || $ts < $from || $ts > $to) {
            return 'out_of_range';
        }
        if ($ts > $now_ts) {
            return 'future';
        }
        return null;
    }

    /**
     * 範囲の始まりと終わり（終わりはその時刻ちょうどまで含む）。日付が不正なら [null, null]。
     *
     * @return array{0:?int, 1:?int}
     */
    public static function bounds(string $work_date, int $boundary_hour = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $work_date)) {
            return [null, null];
        }
        $from = strtotime($work_date . ' 00:00:00 UTC');
        if ($from === false) {
            return [null, null];
        }
        return [$from, $from + 86400 + self::limit_hour($boundary_hour) * 3600];
    }

    /** 翌日の何時まで入れられるか（正午か、それより遅い日付の境界）。打刻画面の入力欄の上限にも使う。 */
    public static function limit_hour(int $boundary_hour = 0): int
    {
        return max(self::NEXT_DAY_LIMIT_HOUR, min(23, max(0, $boundary_hour)));
    }

    /** 画面に出す文。例：「12/10 の打刻として入れられるのは、12/10 0:00 から 12/11 12:00 までです。…」 */
    public static function message(string $code, string $work_date, int $boundary_hour = 0): string
    {
        if ($code === 'future') {
            return 'まだ来ていない日時は入れられません。日時をご確認ください。';
        }
        [$from, $to] = self::bounds($work_date, $boundary_hour);
        if ($from === null) {
            return '対象日が不正です。';
        }
        return sprintf(
            '%s の打刻として入れられるのは、%s 0:00 から %s %d:00 までです。日付をご確認ください。',
            gmdate('n/j', $from),
            gmdate('n/j', $from),
            gmdate('n/j', $to),
            (int) gmdate('G', $to)
        );
    }
}
