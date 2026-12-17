<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 残業申請の予定終了時刻と、実際の退勤打刻のずれ（05 §3.3・§5.2.2／02 §3.3）。純粋関数（DB/WPに触れない）。
 *
 * ・予定終了は「対象日＋予定終了時刻」。予定終了が予定開始と同じか前なら、翌日の時刻とみなす（日をまたぐ残業。
 *   申請フォームの決まりと同じ。ApprovalFormDefinition）。
 * ・退勤打刻は、その勤務日（work_date＝対象日）の取り消していない clock_out のうち最後のもの。
 * ・ずれ＝退勤打刻 − 予定終了（分。秒は切り捨て）。早く帰った場合はマイナス。
 * ・ずれの大きさ（絶対値）がしきい値（分）以上なら「ずれあり」（05 §3.3「差異が 30 分以上」）。
 *   早く帰った場合も、承認の記録と実際が食い違うので対象にする。
 */
final class OvertimeDivergenceCalculator
{
    public const DEFAULT_THRESHOLD = 30;

    /** 予定終了の日時（'Y-m-d H:i:s'）。読めなければ null。 */
    public static function planned_end(string $date, string $start, string $end): ?string
    {
        if (!self::is_date($date) || !self::is_time($start) || !self::is_time($end)) {
            return null;
        }
        $day = new \DateTimeImmutable($date . ' 00:00:00');
        if (strcmp(self::hm($end), self::hm($start)) <= 0) {
            $day = $day->modify('+1 day');
        }
        return $day->format('Y-m-d') . ' ' . self::hm($end) . ':00';
    }

    /**
     * その日の打刻（昇順）から、最後の退勤打刻の時刻。無ければ null。
     *
     * @param array<int, array{punch_type?:string, punched_at?:string}> $logs
     */
    public static function last_clock_out(array $logs): ?string
    {
        $last = null;
        foreach ($logs as $log) {
            if (($log['punch_type'] ?? '') === 'clock_out' && self::is_datetime((string) ($log['punched_at'] ?? ''))) {
                if ($last === null || strcmp((string) $log['punched_at'], $last) >= 0) {
                    $last = (string) $log['punched_at'];
                }
            }
        }
        return $last;
    }

    /** ずれ（分）。退勤打刻 − 予定終了。秒は 0 の方向へ切り捨て。 */
    public static function diff_minutes(string $planned_end, string $punched_at): ?int
    {
        if (!self::is_datetime($planned_end) || !self::is_datetime($punched_at)) {
            return null;
        }
        $sec = (new \DateTimeImmutable($punched_at))->getTimestamp() - (new \DateTimeImmutable($planned_end))->getTimestamp();
        return intdiv($sec, 60);
    }

    public static function is_divergent(?int $diff, int $threshold): bool
    {
        return $diff !== null && abs($diff) >= self::normalize_threshold($threshold);
    }

    /** しきい値は 1 分以上（壊れた値なら既定の 30 分）。 */
    public static function normalize_threshold(int $threshold): int
    {
        return $threshold >= 1 ? $threshold : self::DEFAULT_THRESHOLD;
    }

    /** 「＋1時間32分」「−25分」「±0分」 */
    public static function diff_label(int $diff): string
    {
        if ($diff === 0) {
            return '±0分';
        }
        $abs = abs($diff);
        $h   = intdiv($abs, 60);
        $m   = $abs % 60;
        $text = ($h > 0 ? $h . '時間' : '') . ($m > 0 || $h === 0 ? $m . '分' : '');
        return ($diff > 0 ? '＋' : '−') . $text;
    }

    /** 対象日から見た時刻の表示。「18:00」／日をまたいだら「翌日 1:00」。 */
    public static function time_label(string $date, string $datetime): string
    {
        if (!self::is_datetime($datetime)) {
            return '';
        }
        $d  = new \DateTimeImmutable($datetime);
        $hm = $d->format('G:i');
        if (!self::is_date($date) || $d->format('Y-m-d') === $date) {
            return $hm;
        }
        $days = (int) (new \DateTimeImmutable($date))->diff(new \DateTimeImmutable($d->format('Y-m-d')))->format('%r%a');
        return match (true) {
            $days === 1  => '翌日 ' . $hm,
            $days === -1 => '前日 ' . $hm,
            default      => $d->format('n月j日 ') . $hm,
        };
    }

    /**
     * 残業申請1件のずれ。入力が読めなければ null。
     *
     * @param array<string, mixed> $input overtime の申請内容（target_date・overtime_start_time・overtime_end_time）
     * @return array{date:string, planned_end:string, clock_out:?string, diff:?int, divergent:bool}|null
     */
    public static function compare(array $input, ?string $clock_out, int $threshold): ?array
    {
        $date = (string) ($input['target_date'] ?? '');
        $end  = self::planned_end($date, (string) ($input['overtime_start_time'] ?? ''), (string) ($input['overtime_end_time'] ?? ''));
        if ($end === null) {
            return null;
        }
        $diff = $clock_out !== null ? self::diff_minutes($end, $clock_out) : null;
        return [
            'date'        => $date,
            'planned_end' => $end,
            'clock_out'   => $diff !== null ? $clock_out : null,
            'diff'        => $diff,
            'divergent'   => self::is_divergent($diff, $threshold),
        ];
    }

    /**
     * 同じ日に決裁完了の残業申請が複数あるときは、予定終了がいちばん遅いもので比べる（残業は合計して記録しているため。5j-3）。
     * 同じ時刻なら申請番号の大きいほう。
     *
     * @param array<int, array{planned_end:string}> $compares 申請ID => compare() の結果
     * @return array{0:int, 1:array}|null [申請ID, compare() の結果]
     */
    public static function pick_latest(array $compares): ?array
    {
        $best = null;
        foreach ($compares as $id => $c) {
            if ($best === null || strcmp($c['planned_end'], $best[1]['planned_end']) > 0
                || ($c['planned_end'] === $best[1]['planned_end'] && $id > $best[0])) {
                $best = [(int) $id, $c];
            }
        }
        return $best;
    }

    /** 通知の結果（承認ログに出す）。 */
    public const NOTIFIED_SENT     = 'sent';     // 送れた
    public const NOTIFIED_RETRYING = 'retrying'; // 1回目は送れず、あとで自動で送り直す
    public const NOTIFIED_NO_ROOM  = 'no_room';  // 通知先のチャットルームが未設定

    /**
     * アラートの記録（wp_approval_meta '_divergence_alert' に1件ずつ）。
     *
     * @param array{planned_end:string, clock_out:?string, diff:?int} $c
     */
    public static function alert_record(array $c, int $threshold, string $notified, string $recorded_at): string
    {
        return (string) json_encode([
            'version'     => 1,
            'planned_end' => $c['planned_end'],
            'clock_out'   => $c['clock_out'],
            'diff'        => $c['diff'],
            'threshold'   => $threshold,
            'notified'    => $notified,
            'recorded_at' => $recorded_at,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 承認ログに混ぜて出す行。読めない記録は飛ばす。
     *
     * @param string[] $records alert_record() の JSON（古い順）
     * @return array<int, array{step_order:int, approver_id:int, action:string, comment:string, acted_at:string, label:string}>
     */
    public static function alert_log_entries(array $records, string $date): array
    {
        $out = [];
        foreach ($records as $json) {
            $r = json_decode((string) $json, true);
            if (!is_array($r) || !isset($r['planned_end'], $r['clock_out'], $r['diff'], $r['recorded_at']) || !self::is_datetime((string) $r['recorded_at'])) {
                continue;
            }
            $note = [
                self::NOTIFIED_SENT     => 'チャットでお知らせしました。',
                self::NOTIFIED_RETRYING => 'チャットへの送信に失敗したため、自動で送り直しています。',
                self::NOTIFIED_NO_ROOM  => '通知先のチャットルームが未設定のため、お知らせは送っていません。',
            ][(string) ($r['notified'] ?? '')] ?? '';
            $out[] = [
                'step_order'  => 0,
                'approver_id' => 0,
                'action'      => 'divergence_alert',
                'comment'     => '予定終了 ' . self::time_label($date, (string) $r['planned_end']) . ' → 実際の退勤 '
                    . self::time_label($date, (string) $r['clock_out']) . '（' . self::diff_label((int) $r['diff']) . '）。' . $note,
                'acted_at'    => (string) $r['recorded_at'],
                'label'       => '退勤打刻とのずれを検知',
            ];
        }
        return $out;
    }

    private static function hm(string $t): string
    {
        return substr($t, 0, 5);
    }

    private static function is_date(string $d): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function is_time(string $t): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t) === 1;
    }

    private static function is_datetime(string $dt): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2} ([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $dt) === 1 && self::is_date(substr($dt, 0, 10));
    }
}
