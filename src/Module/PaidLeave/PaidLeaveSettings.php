<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の設定（09 §3.1）。会社全体で1つ。wp_options の ims_paid_leave_settings に保存する。
 *
 * normalize() / validate() は純粋関数（WordPress に触れない）。get() / save() だけが wp_options を読み書きする。
 */
final class PaidLeaveSettings
{
    public const OPTION = 'ims_paid_leave_settings';

    /** 付与日の方式：入社日ごと */
    public const MODE_HIRE_DATE = 'hire_date';
    /** 付与日の方式：全員そろえる */
    public const MODE_UNIFORM = 'uniform';

    public const DEFAULTS = [
        'grant_mode'          => self::MODE_UNIFORM,
        'uniform_month'       => 4,
        'uniform_day'         => 1,
        'notice_after_months' => 9,
        'start_date'          => '',
    ];

    /** 月ごとの最大日（2月は 29日を選べない：うるう年にしか来ないため）。 */
    private const MONTH_DAYS = [1 => 31, 2 => 28, 3 => 31, 4 => 30, 5 => 31, 6 => 30, 7 => 31, 8 => 31, 9 => 30, 10 => 31, 11 => 30, 12 => 31];

    /**
     * 保存されている値（壊れていれば初期値に戻した値）。
     *
     * @return array{grant_mode:string,uniform_month:int,uniform_day:int,notice_after_months:int,start_date:string}
     */
    public static function get(): array
    {
        $saved = get_option(self::OPTION, []);
        return self::normalize(is_array($saved) ? $saved : []);
    }

    /**
     * 画面の入力を確かめて保存する。エラーがあれば何も保存しない。
     *
     * @param array<string, mixed> $input
     * @return array<int, string> エラー（空なら保存した）
     */
    public static function save(array $input): array
    {
        $checked = self::validate($input);
        if ($checked['errors'] === []) {
            update_option(self::OPTION, $checked['values'], false);
        }
        return $checked['errors'];
    }

    /**
     * 保存されている値を使える形にそろえる。おかしな値は初期値にする。
     *
     * @param array<string, mixed> $saved
     * @return array{grant_mode:string,uniform_month:int,uniform_day:int,notice_after_months:int,start_date:string}
     */
    public static function normalize(array $saved): array
    {
        $v = self::DEFAULTS;

        $mode = $saved['grant_mode'] ?? null;
        if (in_array($mode, [self::MODE_HIRE_DATE, self::MODE_UNIFORM], true)) {
            $v['grant_mode'] = $mode;
        }

        $month = self::int_or_null($saved['uniform_month'] ?? null);
        $day   = self::int_or_null($saved['uniform_day'] ?? null);
        if ($month !== null && $day !== null && self::is_valid_month_day($month, $day)) {
            $v['uniform_month'] = $month;
            $v['uniform_day']   = $day;
        }

        $months = self::int_or_null($saved['notice_after_months'] ?? null);
        if ($months !== null && $months >= 1 && $months <= 11) {
            $v['notice_after_months'] = $months;
        }

        $start = is_string($saved['start_date'] ?? null) ? self::parse_date($saved['start_date']) : null;
        if ($start !== null) {
            $v['start_date'] = $start;
        }

        return $v;
    }

    /**
     * 画面の入力を確かめる。
     *
     * @param array<string, mixed> $input
     * @return array{values: array{grant_mode:string,uniform_month:int,uniform_day:int,notice_after_months:int,start_date:string}, errors: array<int, string>}
     */
    public static function validate(array $input): array
    {
        $errors = [];

        $mode = (string) ($input['grant_mode'] ?? '');
        if (!in_array($mode, [self::MODE_HIRE_DATE, self::MODE_UNIFORM], true)) {
            $errors[] = '付与日の決め方を選んでください。';
        }

        $month = self::int_or_null($input['uniform_month'] ?? null);
        $day   = self::int_or_null($input['uniform_day'] ?? null);
        if ($month === null || $day === null || !self::is_valid_month_day($month, $day)) {
            $errors[] = 'そろえる日に、ある日付を選んでください（2月29日は選べません）。';
        }

        $months = self::int_or_null($input['notice_after_months'] ?? null);
        if ($months === null || $months < 1 || $months > 11) {
            $errors[] = '年5日のお知らせを出す時期は、1〜11か月後から選んでください。';
        }

        $start_raw = trim((string) ($input['start_date'] ?? ''));
        $start     = $start_raw === '' ? '' : self::parse_date($start_raw);
        if ($start === null) {
            $errors[] = sprintf('管理を始めた日は「2026-04-01」の形で入力してください（「%s」）。', $start_raw);
        }

        $values = self::normalize([
            'grant_mode'          => $mode,
            'uniform_month'       => $month,
            'uniform_day'         => $day,
            'notice_after_months' => $months,
            'start_date'          => (string) $start,
        ]);
        return ['values' => $values, 'errors' => $errors];
    }

    /** その月にある日か（2月29日は不可）。 */
    public static function is_valid_month_day(int $month, int $day): bool
    {
        return isset(self::MONTH_DAYS[$month]) && $day >= 1 && $day <= self::MONTH_DAYS[$month];
    }

    /** 月ごとの最大日（画面の選択肢用）。 */
    public static function days_in_month(int $month): int
    {
        return self::MONTH_DAYS[$month] ?? 31;
    }

    private static function int_or_null(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]{1,3}\z/', trim($value))) {
            return (int) trim($value);
        }
        return null;
    }

    private static function parse_date(string $input): ?string
    {
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', trim($input), $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return trim($input);
    }
}
