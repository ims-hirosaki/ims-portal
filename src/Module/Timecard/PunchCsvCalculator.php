<?php

declare(strict_types=1);

namespace IMS\Module\Timecard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * テスト期間中の臨時機能「勤怠の CSV 取り込み」の判定（純粋関数。DB・WordPress に触れない）。
 *
 * 要件定義書には無い臨時機能（2026-12-18 ユーザー依頼。02 §4.3 の実装メモ）。
 * テスト環境で過去の勤怠を一度に用意するため、1行＝1人の1日分の打刻を CSV で受け取る。
 *
 * 列（順序固定）：A 社員番号 / B 日付 / C 出勤 / D 退勤 / E 休憩開始 / F 休憩終了
 * ・日付は 2026-11-04・2026/11/04・2026/11/4 のいずれも可。
 * ・時刻は 9:00・09:00・09:00:00 のいずれも可（秒は切り捨て）。
 * ・退勤が出勤以前の時刻なら翌日の退勤（夜勤）として扱う。休憩も出勤より前の時刻なら翌日。
 * ・休憩は開始・終了の両方を書くか、両方を空にする。
 * ・日付は「今日より前」だけ（今日以降は通常の打刻と食い違うため受け付けない）。
 * ・昨日の夜勤で、退勤が今より後の時刻になる行も受け付けない（修正管理表 A43）。
 * ・同じ社員・同じ日付の行が2つ以上あれば、2つ目以降はエラー。
 *
 * 社員の有無・退職・締め・既存の打刻の確認は DB が要るので PunchCsvImporter が行う。
 */
final class PunchCsvCalculator
{
    public const COLUMN_LABELS = ['社員番号', '日付', '出勤', '退勤', '休憩開始', '休憩終了'];

    /** 打刻ログの note に入れる目印（打刻ログ照会で見分けるため） */
    public const NOTE = 'CSV取り込み（テスト用）';

    /** 1回に取り込める行数の上限（タイムアウト防止） */
    public const MAX_ROWS = 3000;

    /**
     * CSV の各行を検証し、取り込む打刻の並びに変換する。
     *
     * @param array<int, array<int, string>> $rows  parse 済みの CSV（ヘッダ行を含んでもよい）
     * @param string                         $today サイト時刻の今日（Y-m-d）
     * @param string|null                    $now   サイト時刻の今（Y-m-d H:i:s）。退勤が今より後の行を止める（A43）
     * @return array{
     *   valid: array<int, array{line:int, code:string, work_date:string, punches:array<int, array{punch_type:string, punched_at:string}>}>,
     *   errors: array<int, array{line:int, code:string, messages:array<int,string>}>,
     *   fatal: ?string
     * }
     */
    public static function evaluate(array $rows, string $today, ?string $now = null): array
    {
        $out = ['valid' => [], 'errors' => [], 'fatal' => null];

        $offset = 0;
        if (isset($rows[0][0]) && trim(self::strip_bom($rows[0][0])) === self::COLUMN_LABELS[0]) {
            $offset = 1;
        }
        if (count($rows) - $offset <= 0) {
            $out['fatal'] = 'データの行がありません。';
            return $out;
        }
        if (count($rows) - $offset > self::MAX_ROWS) {
            $out['fatal'] = sprintf('1回に取り込めるのは %d 行までです。ファイルを分けてください。', self::MAX_ROWS);
            return $out;
        }

        $seen = [];
        foreach ($rows as $i => $cells) {
            if ($i < $offset) {
                continue;
            }
            $line  = $i + 1;
            $cells = array_map(static fn ($v): string => trim((string) $v), array_pad(array_slice($cells, 0, 6), 6, ''));
            [$code, $date_raw, $in_raw, $out_raw, $bin_raw, $bout_raw] = $cells;

            $result = self::evaluate_row($code, $date_raw, $in_raw, $out_raw, $bin_raw, $bout_raw, $today, $now);
            if ($result['messages'] !== []) {
                $out['errors'][] = ['line' => $line, 'code' => $code, 'messages' => $result['messages']];
                continue;
            }

            $key = $code . '|' . $result['work_date'];
            if (isset($seen[$key])) {
                $out['errors'][] = ['line' => $line, 'code' => $code, 'messages' => [
                    sprintf('同じ社員・同じ日付の行が %d 行目にもあります。', $seen[$key]),
                ]];
                continue;
            }
            $seen[$key] = $line;

            $out['valid'][] = [
                'line'      => $line,
                'code'      => $code,
                'work_date' => $result['work_date'],
                'punches'   => $result['punches'],
            ];
        }

        return $out;
    }

    /**
     * 1行分の検証と変換。
     *
     * @return array{messages: array<int,string>, work_date: string, punches: array<int, array{punch_type:string, punched_at:string}>}
     */
    public static function evaluate_row(
        string $code,
        string $date_raw,
        string $in_raw,
        string $out_raw,
        string $bin_raw,
        string $bout_raw,
        string $today,
        ?string $now = null
    ): array {
        $messages = [];

        if ($code === '') {
            $messages[] = '社員番号が空です。';
        }

        $date = self::normalize_date($date_raw);
        if ($date === null) {
            $messages[] = $date_raw === '' ? '日付が空です。' : sprintf('日付「%s」が読めません（例：2026-11-04）。', $date_raw);
        } elseif ($date >= $today) {
            $messages[] = '今日より前の日付だけ取り込めます。';
        }

        $in   = self::parse_time($in_raw, '出勤', true, $messages);
        $outt = self::parse_time($out_raw, '退勤', true, $messages);
        $bin  = self::parse_time($bin_raw, '休憩開始', false, $messages);
        $bout = self::parse_time($bout_raw, '休憩終了', false, $messages);

        if (($bin_raw === '') !== ($bout_raw === '')) {
            $messages[] = '休憩は開始と終了の両方を書くか、両方を空にしてください。';
        }

        if ($messages !== [] || $date === null || $in === null || $outt === null) {
            return ['messages' => $messages, 'work_date' => (string) $date, 'punches' => []];
        }

        // 出勤からの経過分に直す（出勤より前の時刻は翌日扱い）
        $rel = static function (int $t) use ($in): int {
            return $t > $in ? $t - $in : $t - $in + 1440;
        };
        $out_rel = $outt > $in ? $outt - $in : $outt - $in + 1440; // 出勤と同時刻の退勤は24時間後

        $punches_rel = [['clock_in', 0]];
        if ($bin !== null && $bout !== null) {
            $bin_rel  = $bin === $in ? 0 : $rel($bin);
            $bout_rel = $rel($bout);
            if (!($bin_rel > 0 && $bin_rel < $bout_rel && $bout_rel < $out_rel)) {
                $messages[] = '時刻の順番が合いません（出勤 → 休憩開始 → 休憩終了 → 退勤 の順にしてください）。';
                return ['messages' => $messages, 'work_date' => $date, 'punches' => []];
            }
            $punches_rel[] = ['break_in', $bin_rel];
            $punches_rel[] = ['break_out', $bout_rel];
        }
        $punches_rel[] = ['clock_out', $out_rel];

        $base = (int) strtotime($date . ' 00:00:00 UTC') + $in * 60;
        $punches = [];
        foreach ($punches_rel as [$type, $minutes]) {
            $punches[] = ['punch_type' => $type, 'punched_at' => gmdate('Y-m-d H:i:s', $base + $minutes * 60)];
        }

        // A43：昨日の夜勤（例：22:00 出勤・12:00 退勤）を朝に取り込むと、退勤が今より後になる
        $last = $punches[count($punches) - 1]['punched_at'];
        if ($now !== null && $last > $now) {
            return [
                'messages'  => [sprintf('退勤（%s）がまだ来ていない時刻です。退勤の時刻を過ぎてから取り込んでください。', gmdate('n/j G:i', (int) strtotime($last . ' UTC')))],
                'work_date' => $date,
                'punches'   => [],
            ];
        }

        return ['messages' => [], 'work_date' => $date, 'punches' => $punches];
    }

    /** 日付を Y-m-d にそろえる。読めなければ null。 */
    public static function normalize_date(string $raw): ?string
    {
        if (!preg_match('/^(\d{4})[\-\/](\d{1,2})[\-\/](\d{1,2})$/', trim($raw), $m)) {
            return null;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if (!checkdate($mo, $d, $y)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    /**
     * 時刻を 0:00 からの分に直す。空欄は null（必須ならエラー）。
     *
     * @param array<int,string> $messages
     */
    private static function parse_time(string $raw, string $label, bool $required, array &$messages): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            if ($required) {
                $messages[] = sprintf('%sの時刻が空です。', $label);
            }
            return null;
        }
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $raw, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            $messages[] = sprintf('%sの時刻「%s」が読めません（例：9:00）。', $label, $raw);
            return null;
        }
        return (int) $m[1] * 60 + (int) $m[2];
    }

    private static function strip_bom(string $s): string
    {
        return str_starts_with($s, "\xEF\xBB\xBF") ? substr($s, 3) : $s;
    }
}
