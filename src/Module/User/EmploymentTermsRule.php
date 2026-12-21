<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の計算に使う社員情報（入社日・退職日・週の所定労働日数・年間の所定労働日数）の入力ルール。純粋関数。
 * 09_paid_leave.md §3.2 / 01 §3.3 ①。
 *
 * 社員編集画面（AdminUserFields）と社員CSVの取り込み（CsvImporter）の両方からこれを呼ぶ（同じ判定を二重に書かない）。
 */
final class EmploymentTermsRule
{
    /** 項目キー（usermeta のキーと同じ） => 画面・CSV での名前 */
    public const LABELS = [
        'hire_date'        => '入社日',
        'retirement_date'  => '退職日',
        'weekly_work_days' => '週の所定労働日数',
        'annual_work_days' => '年間の所定労働日数',
    ];

    private const DATE_KEYS   = ['hire_date', 'retirement_date'];
    private const NUMBER_MAX  = ['weekly_work_days' => 7, 'annual_work_days' => 366];

    /**
     * 入力を確かめて、保存する形にそろえる。
     *
     * 空欄は ''（社員編集画面では「未登録にする」、CSV では「変えない」。どちらにするかは呼ぶ側が決める）。
     * 退職日が入社日より前かどうかは、空欄の項目を $current（今の値）で補って確かめる。
     *
     * @param array<string, string> $raw     項目キー => 入力値
     * @param array<string, string> $current 項目キー => 今の値（CSV のとき。画面では []）
     * @return array{values: array<string, string>, errors: array<int, string>}
     */
    public static function validate(array $raw, array $current = []): array
    {
        $values = [];
        $errors = [];

        foreach (self::DATE_KEYS as $key) {
            $input = trim((string) ($raw[$key] ?? ''));
            $values[$key] = '';
            if ($input === '') {
                continue;
            }
            $date = self::parse_date($input);
            if ($date === null) {
                $errors[] = sprintf('%sは「2026-04-01」または「2026/4/1」の形で入力してください（「%s」）。', self::LABELS[$key], $input);
                continue;
            }
            $values[$key] = $date;
        }

        foreach (self::NUMBER_MAX as $key => $max) {
            $input = trim((string) ($raw[$key] ?? ''));
            $values[$key] = '';
            if ($input === '') {
                continue;
            }
            if (!preg_match('/\A[0-9]+\z/', $input) || (int) $input < 1 || (int) $input > $max) {
                $errors[] = sprintf('%sは 1〜%d の整数で入力してください（「%s」）。', self::LABELS[$key], $max, $input);
                continue;
            }
            $values[$key] = (string) (int) $input;
        }

        $hire   = $values['hire_date'] !== '' ? $values['hire_date'] : (string) ($current['hire_date'] ?? '');
        $retire = $values['retirement_date'] !== '' ? $values['retirement_date'] : (string) ($current['retirement_date'] ?? '');
        if ($hire !== '' && $retire !== '' && $retire < $hire) {
            $errors[] = sprintf('退職日（%s）が入社日（%s）より前になっています。', $retire, $hire);
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * 「2026-04-01」「2026/4/1」「2026-4-1」を Y-m-d にする。存在しない日付・形の違うものは null。
     */
    public static function parse_date(string $input): ?string
    {
        if (!preg_match('#\A(\d{4})[-/](\d{1,2})[-/](\d{1,2})\z#', trim($input), $m)) {
            return null;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if (!checkdate($mo, $d, $y)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    /**
     * 社員編集画面に出す注意（有給を計算できない理由）。問題が無ければ null。
     */
    public static function missing_notice(string $hire_date, string $weekly_work_days, string $annual_work_days): ?string
    {
        $missing = [];
        if ($hire_date === '') {
            $missing[] = self::LABELS['hire_date'];
        }
        if ($weekly_work_days === '' && $annual_work_days === '') {
            $missing[] = self::LABELS['weekly_work_days'];
        }
        if ($missing === []) {
            return null;
        }
        return implode('・', $missing) . 'が未登録のため、この社員の有給の付与日数を計算できません。';
    }
}
