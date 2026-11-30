<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\BusinessRepository;
use IMS\Module\Attendance\MonthlySummaryRepository;
use IMS\Module\Attendance\MonthlySummaryCalculator;
use IMS\Module\Attendance\SalaryCycleSettings;
use IMS\Module\User\EmployeeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 交通費・車両借り上げCSVの出力対象を集める（04 §4.2。4k）。読み取り専用。
 *
 * 出力対象：指定の月度が「確定済み」（confirmed）の社員のみ（§4.2「`confirmed` データのみ」）。退職者も含める。
 * 社員番号が未登録の社員も、番号を空にして出力する（交通費は社員名でも突き合わせられるため）。
 */
final class TravelCsvExportService
{
    public const TYPE_DETAIL  = 'detail';
    public const TYPE_SUMMARY = 'summary';

    /**
     * $with_rows = false のときは確定済みの社員数だけ数える（画面表示用）。
     *
     * @return array{count:int, detail: array<int, array<int, string>>, summary: array<int, array<int, string>>}
     */
    public static function collect(string $year_month, bool $with_rows = true): array
    {
        $period = SalaryCycleSettings::period_for_year_month($year_month);
        $mode   = CalcSettings::rounding_mode();

        $businesses = [];
        foreach (BusinessRepository::all(true) as $b) {
            $businesses[(int) $b['business_id']] = ['code' => (string) $b['business_code'], 'name' => (string) $b['business_name']];
        }

        $keyed_detail  = [];
        $keyed_summary = [];
        $count = 0;
        foreach (EmployeeRepository::list_employees(true) as $user) {
            $summary = MonthlySummaryRepository::find($user->ID, $year_month);
            if ($summary === null || (string) $summary['status'] !== MonthlySummaryCalculator::CONFIRMED) {
                continue;
            }
            $count++;
            if (!$with_rows) {
                continue;
            }

            $u    = ['code' => trim((string) get_user_meta($user->ID, 'employee_code', true)), 'name' => (string) $user->display_name];
            $recs = array_merge(
                array_values(ExpenseRepository::commutes_in_range($user->ID, $period['start'], $period['end'])),
                ExpenseRepository::vehicles_in_range($user->ID, $period['start'], $period['end'])
            );
            usort($recs, static fn(array $a, array $b): int => [(string) $a['work_date'], (int) ($a['expense_type'] !== 'commute'), (int) $a['id']] <=> [(string) $b['work_date'], (int) ($b['expense_type'] !== 'commute'), (int) $b['id']]);

            $sort = $u['code'] . "\0" . str_pad((string) $user->ID, 12, '0', STR_PAD_LEFT);
            foreach ($recs as $i => $r) {
                $b = $r['business_id'] !== null ? ($businesses[(int) $r['business_id']] ?? null) : null;
                $keyed_detail[$sort . "\0" . str_pad((string) $i, 6, '0', STR_PAD_LEFT)] = TravelCsvBuilder::detail_row($r, $u, $year_month, $b, $mode);
            }
            $keyed_summary[$sort] = TravelCsvBuilder::summary_rows($recs, $u, $year_month, $businesses);
        }

        ksort($keyed_detail, SORT_STRING);
        ksort($keyed_summary, SORT_STRING);

        return [
            'count'   => $count,
            'detail'  => array_values($keyed_detail),
            'summary' => array_merge([], ...array_values($keyed_summary)),
        ];
    }

    public static function csv(string $type, array $rows): string
    {
        return $type === self::TYPE_SUMMARY
            ? TravelCsvBuilder::to_csv(TravelCsvBuilder::SUMMARY_HEADERS, $rows)
            : TravelCsvBuilder::to_csv(TravelCsvBuilder::DETAIL_HEADERS, $rows);
    }

    public static function filename(string $type, string $year_month): string
    {
        return 'travel_' . ($type === self::TYPE_SUMMARY ? 'summary_' : 'detail_') . str_replace('-', '', $year_month) . '.csv';
    }
}
