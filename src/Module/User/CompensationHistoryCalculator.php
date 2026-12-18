<?php

declare(strict_types=1);

namespace IMS\Module\User;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 基本給・手当の変更履歴（wp_salary_history / wp_user_allowances）の判定を行う純粋ロジック（01 §3.4）。
 * DB/WordPress に触れない。
 *
 * 行は ['id', 'amount', 'effective_date', 'voided_at'] の形で受け取る（基本給は base_salary を amount に読み替えて渡す）。
 * 取り消した行（voided_at が入っている行）は、今の金額・予定の判定に使わない。
 * 同じ適用開始日の行が複数あるときは、後から登録した行（id が大きい方）を採用する
 * （03 の SalarySnapshotCalculator と同じ並び順）。
 */
final class CompensationHistoryCalculator
{
    /**
     * 今日時点で有効な行（適用開始日が今日以前の、取り消していない行のうち最新）。無ければ null。
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    public static function current(array $rows, string $today): ?array
    {
        $latest = null;
        foreach (self::active($rows) as $row) {
            if ((string) $row['effective_date'] > $today) {
                continue;
            }
            if ($latest === null || self::compare($row, $latest) > 0) {
                $latest = $row;
            }
        }
        return $latest;
    }

    /**
     * 明日以降に適用される予定の行（取り消していないもの）を、適用開始日の早い順に返す。
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function scheduled(array $rows, string $today): array
    {
        $future = array_values(array_filter(
            self::active($rows),
            static fn(array $row): bool => (string) $row['effective_date'] > $today
        ));
        usort($future, static fn(array $a, array $b): int => self::compare($a, $b));
        return $future;
    }

    /**
     * 画面に出す履歴（取り消した行も含む）を、適用開始日の新しい順に返す。
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function history(array $rows): array
    {
        usort($rows, static fn(array $a, array $b): int => self::compare($b, $a));
        return $rows;
    }

    /**
     * 変更フォームの入力（金額・適用開始日）を確かめる。
     * 両方とも空なら変更なし（change = null）。金額だけ・日付だけの入力はエラーにする
     * （以前は日付が空だと今日の日付を黙って使っていたため、適用開始日の誤りが起きていた）。
     *
     * @return array{change: ?array{amount:int, effective_date:string}, error: ?string}
     */
    public static function validate_change(string $amount_raw, string $date_raw, string $label): array
    {
        $amount_raw = trim(mb_convert_kana($amount_raw, 'n'));
        $amount_raw = str_replace([',', '，'], '', $amount_raw);
        $date_raw   = trim($date_raw);

        if ($amount_raw === '' && $date_raw === '') {
            return ['change' => null, 'error' => null];
        }
        if ($amount_raw === '') {
            return ['change' => null, 'error' => sprintf('%s：適用開始日だけが入っています。新しい金額も入れてください。', $label)];
        }
        if (!preg_match('/^\d{1,9}$/', $amount_raw)) {
            return ['change' => null, 'error' => sprintf('%s：金額は0以上の整数（円）で入れてください。', $label)];
        }
        if ($date_raw === '') {
            return ['change' => null, 'error' => sprintf('%s：適用開始日を入れてください。', $label)];
        }
        if (!self::is_valid_date($date_raw)) {
            return ['change' => null, 'error' => sprintf('%s：適用開始日の形が正しくありません。', $label)];
        }
        return ['change' => ['amount' => (int) $amount_raw, 'effective_date' => $date_raw], 'error' => null];
    }

    public static function is_valid_date(string $value): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function active(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => ($row['voided_at'] ?? null) === null || $row['voided_at'] === ''
        ));
    }

    /** 適用開始日 → id の順に比べる */
    private static function compare(array $a, array $b): int
    {
        $by_date = strcmp((string) $a['effective_date'], (string) $b['effective_date']);
        return $by_date !== 0 ? $by_date : ((int) $a['id'] <=> (int) $b['id']);
    }
}
