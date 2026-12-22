<?php

declare(strict_types=1);

namespace IMS\Module\Timecard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 打刻の「追加」画面に最初から入れておく時刻（02 §3.4。Phase 5aa-1）の判定。
 *
 * ・4種別それぞれ 'HH:MM' か空（空＝本人が空欄で保存した。追加画面は 0:00）。
 * ・本人がまだ一度も保存していなければ、全員共通の初期値 INITIAL を使う（5aa-2）。
 * ・出勤より早い時刻は翌日とみなす（夜勤。PunchCsvCalculator と同じ考え方）。出勤が空なら翌日扱いはしない。
 * 入力欄の初期値だけに使い、打刻が自動で入ることはない。WordPress に触れない純粋関数。
 */
final class PunchDefaultTimes
{
    /** 種別 => 画面での呼び名（時刻の順番どおり） */
    public const LABELS = [
        StatusCalculator::CLOCK_IN  => '出勤',
        StatusCalculator::BREAK_IN  => '休憩開始',
        StatusCalculator::BREAK_OUT => '休憩終了',
        StatusCalculator::CLOCK_OUT => '退勤',
    ];

    /** 本人がまだ設定していないときの時刻（全員共通。2026-12-22 ユーザー指定） */
    public const INITIAL = [
        StatusCalculator::CLOCK_IN  => '08:30',
        StatusCalculator::BREAK_IN  => '12:00',
        StatusCalculator::BREAK_OUT => '12:45',
        StatusCalculator::CLOCK_OUT => '17:15',
    ];

    /**
     * 保存されている値から、使う時刻を決める。未保存（配列でない）なら INITIAL、
     * 保存済みなら空欄も含めて本人の設定どおり。
     *
     * @return array<string, string>
     */
    public static function from_saved(mixed $saved): array
    {
        return is_array($saved) ? self::normalize($saved) : self::INITIAL;
    }

    /**
     * 4種別をそろえ、時刻として読めない値は空にする。
     *
     * @return array<string, string>
     */
    public static function normalize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = [];
        foreach (array_keys(self::LABELS) as $type) {
            $value      = $raw[$type] ?? '';
            $value      = is_string($value) ? trim($value) : '';
            $out[$type] = self::is_time($value) ? $value : '';
        }
        return $out;
    }

    /**
     * 追加画面に渡す形。設定のある種別だけを返す。
     *
     * @return array<string, array{time:string, next_day:bool}>
     */
    public static function resolve(mixed $raw): array
    {
        $times = self::normalize($raw);
        $start = $times[StatusCalculator::CLOCK_IN];
        $out   = [];
        foreach ($times as $type => $time) {
            if ($time !== '') {
                $out[$type] = ['time' => $time, 'next_day' => $start !== '' && $time < $start];
            }
        }
        return $out;
    }

    /**
     * 保存前の入力チェック。問題がなければ空配列。
     *
     * @param int $limit_hour 翌日の何時まで打刻を入れられるか（PunchDatetimeRange::limit_hour()）
     * @return array<int, string>
     */
    public static function errors(mixed $raw, int $limit_hour = PunchDatetimeRange::NEXT_DAY_LIMIT_HOUR): array
    {
        $raw    = is_array($raw) ? $raw : [];
        $errors = [];
        foreach (self::LABELS as $type => $label) {
            $value = $raw[$type] ?? '';
            if (!is_string($value) || (trim($value) !== '' && !self::is_time(trim($value)))) {
                $errors[] = $label . 'の時刻を正しく入力してください。';
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        $previous = null;
        foreach (self::resolve($raw) as $type => $item) {
            if ($item['next_day'] && $item['time'] > sprintf('%02d:00', $limit_hour)) {
                return [sprintf(
                    '%sの時刻をご確認ください。出勤より早い時刻は翌日として扱い、翌日 %d:00 までにできます。',
                    self::LABELS[$type],
                    $limit_hour
                )];
            }
            $position = ($item['next_day'] ? '1 ' : '0 ') . $item['time'];
            if ($previous !== null && $position <= $previous) {
                return ['時刻の順番が合いません。出勤 → 休憩開始 → 休憩終了 → 退勤 の順にしてください。'];
            }
            $previous = $position;
        }
        return [];
    }

    private static function is_time(string $value): bool
    {
        return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value) === 1;
    }
}
