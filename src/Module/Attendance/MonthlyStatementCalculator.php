<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 集計表タブ（月次総括表。03_attendance_management.md §4.1「集計表タブ」。3l）の値を組み立てる
 * 純粋ロジック。DB/WordPressに触れない。印刷用勤務表（3k）も月次集計の値はここから取る。
 *
 * 04（交通費・車両借上げ）が未実装のため、交通費・車両借り上げの内訳と、それらを含む総支給額は
 * 扱わない。ここでの「支給額の小計」は基本給＋各手当のみ。
 */
final class MonthlyStatementCalculator
{
    /**
     * 月次集計の値。
     * ・確定済み（confirmed）：最終承認で保存した total_*。
     * ・提出済み・チェック済み：今の日別データから計算した値。最終承認で保存する値と同じ計算（A4）なので、
     *   提出後に人事が打刻を直していても、承認する人が見る数字と保存される数字が一致する（5ab-4・A55）。
     * ・未提出・差し戻し中：今の入力内容から計算した参考値（is_final = false）。
     *
     * @param array<string, mixed>|null $summary wp_monthly_summary の1行
     * @param array<string, array<string, mixed>> $days AttendanceGridService::month_data()['days']
     * @return array{is_final:bool, total_work_days:int, total_actual_minutes:int, total_overtime_legal:int,
     *               total_overtime_illegal:int, total_late_night_min:int, total_paid_leave_days:float}
     */
    public static function totals(?array $summary, array $days): array
    {
        $status = $summary !== null ? (string) $summary['status'] : MonthlySummaryCalculator::DRAFT;
        $is_final = $summary !== null
            && ($summary['total_actual_minutes'] ?? null) !== null
            && !in_array($status, MonthlySummaryCalculator::SUBMITTABLE_FROM, true);

        $source = $is_final && self::is_confirmed($summary) ? $summary : MonthlySummaryCalculator::aggregate($days);

        return [
            'is_final'               => $is_final,
            'total_work_days'        => (int) $source['total_work_days'],
            'total_actual_minutes'   => (int) $source['total_actual_minutes'],
            'total_overtime_legal'   => (int) $source['total_overtime_legal'],
            'total_overtime_illegal' => (int) $source['total_overtime_illegal'],
            'total_late_night_min'   => (int) $source['total_late_night_min'],
            'total_paid_leave_days'  => (float) $source['total_paid_leave_days'],
        ];
    }

    /**
     * 時間休の取得日数と合計時間（分）。
     *
     * @param array<string, array<string, mixed>> $days
     * @return array{days:int, minutes:int}
     */
    public static function hourly_leave(array $days): array
    {
        $count   = 0;
        $minutes = 0;
        foreach ($days as $day) {
            if ((string) ($day['attendance_flag'] ?? '') !== AttendanceFlagCalculator::HOURLY_LEAVE) {
                continue;
            }
            $count++;
            $minutes += max(0, (int) ($day['hourly_leave_minutes'] ?? 0));
        }
        return ['days' => $count, 'minutes' => $minutes];
    }

    /** 最終承認済み（confirmed）の月か。 */
    public static function is_confirmed(?array $summary): bool
    {
        return $summary !== null && (string) $summary['status'] === MonthlySummaryCalculator::CONFIRMED;
    }

    /**
     * 給与・手当（§4.1「スナップショット値を表示」）。
     * ・最終承認済みの月：最終承認で記録された値（snapshot_*）だけを使う。3gより前に確定した月で未記録なら recorded = false。
     * ・最終承認前の月：$estimate（今の給与設定から求めた、対象月末日時点の値。SalarySnapshotRepository::values_for_month()）
     *   があれば、それを見込みとして返す（is_estimate = true。4af・ユーザー確認済み）。基本給も手当も無ければ recorded = false。
     *
     * 手当の並びは手当マスタの表示順。無効化された手当も記録されていれば表示する（§2.2）。
     * 手当マスタから消えた手当IDは「（削除された手当）」として末尾に出し、合計からは落とさない。
     *
     * @param array<string, mixed>|null $summary
     * @param array<int, array<string, mixed>> $allowance_masters MasterRepository::all('allowance')（表示順）
     * @param array{base_salary:?int, allowances_json:string}|null $estimate 最終承認前の見込みに使う値
     * @return array{recorded:bool, is_estimate:bool, base_salary:?int, allowances: array<int, array{name:string, amount:int}>, subtotal:?int}
     */
    public static function salary(?array $summary, array $allowance_masters, ?array $estimate = null): array
    {
        $empty = ['recorded' => false, 'is_estimate' => false, 'base_salary' => null, 'allowances' => [], 'subtotal' => null];
        if (self::is_confirmed($summary)) {
            $json = $summary['snapshot_allowances'] ?? null;
            if (($summary['snapshot_base_salary'] ?? null) === null && ($json === null || $json === '')) {
                return $empty; // 3gより前に確定した月など、記録が無い
            }
            $base = $summary['snapshot_base_salary'] !== null ? (int) $summary['snapshot_base_salary'] : null;
            return self::build_salary($base, $json, $allowance_masters, false);
        }

        if ($estimate === null) {
            return $empty;
        }
        $json = (string) ($estimate['allowances_json'] ?? '');
        $base = $estimate['base_salary'] ?? null;
        if ($base === null && ($json === '' || $json === '{}' || $json === '[]')) {
            return $empty; // 基本給も手当も登録されていない
        }
        return self::build_salary($base !== null ? (int) $base : null, $json, $allowance_masters, true);
    }

    /**
     * @param array<int, array<string, mixed>> $allowance_masters
     * @return array{recorded:bool, is_estimate:bool, base_salary:?int, allowances: array<int, array{name:string, amount:int}>, subtotal:int}
     */
    private static function build_salary(?int $base, mixed $json, array $allowance_masters, bool $is_estimate): array
    {
        $amounts = [];
        if (is_string($json) && $json !== '') {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                foreach ($decoded as $id => $amount) {
                    $amounts[(int) $id] = (int) $amount;
                }
            }
        }

        $allowances = [];
        foreach ($allowance_masters as $m) {
            $id = (int) $m['id'];
            if (!array_key_exists($id, $amounts)) {
                continue;
            }
            $allowances[] = ['name' => (string) $m['allowance_name'], 'amount' => $amounts[$id]];
            unset($amounts[$id]);
        }
        ksort($amounts);
        foreach ($amounts as $amount) {
            $allowances[] = ['name' => '（削除された手当）', 'amount' => $amount];
        }

        return [
            'recorded'    => true,
            'is_estimate' => $is_estimate,
            'base_salary' => $base,
            'allowances'  => $allowances,
            'subtotal'    => ($base ?? 0) + array_sum(array_column($allowances, 'amount')),
        ];
    }

    /**
     * 総支給額（§4.1「基本給＋手当＋在宅ワーク手当＋交通費＋車両借り上げ」）。基本給・手当が無い（未記録・未登録）ときは null を返す。
     * 最終承認前は salary() の見込みから求めた見込み額になる（4af）。交通費・車両借り上げが渡されない（04が無い）ときは 0 円として足す。
     *
     * @param array{recorded:bool, subtotal:?int} $salary salary() の結果
     * @param array<string, mixed>|null $expenses ims_monthly_statement_expenses の結果（commute・vehicle それぞれの total）
     */
    public static function gross_total(array $salary, ?array $expenses, int $remote_allowance = 0): ?int
    {
        if (!$salary['recorded']) {
            return null;
        }
        return (int) $salary['subtotal'] + $remote_allowance + (int) ($expenses['commute']['total'] ?? 0) + (int) ($expenses['vehicle']['total'] ?? 0);
    }

    /** 金額表記（「215,000円」）。 */
    public static function yen(int $amount): string
    {
        return number_format($amount) . '円';
    }

    /** 日数表記（1.5 → 「1.5日」、2.0 → 「2日」）。 */
    public static function days_label(float $days): string
    {
        $s = number_format($days, 1, '.', '');
        return (str_ends_with($s, '.0') ? substr($s, 0, -2) : $s) . '日';
    }
}
