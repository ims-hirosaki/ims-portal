<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

/**
 * スタッフ画面「交通費」タブの表示用データの組み立て（04 §4.1）。DB/WPに触れない純粋関数。
 */
final class TravelTabCalculator
{
    public const REMOTE = 'remote'; // 出社していない在宅の日（勤怠フラグではない。5ac-2）

    /** 0円処理になる勤怠フラグ（CommutePlanner と同じ）と、画面の理由ラベル。 */
    private const ZERO_REASON = [
        'paid_leave'           => '有給',
        'legal_substitute'     => '法定振替休',
        'scheduled_substitute' => '所定振替休',
        self::REMOTE           => '在宅',
    ];

    /**
     * 期間の1日ごとに行を作る。通勤は通常1日1件、往路・復路に分けた日は2件（往路→復路）。
     * 通勤レコードの無い日は record = null の1行。
     *
     * @param array<int, array<string, mixed>>           $commutes         期間内の通勤レコード（work_date を持つ。同じ日は往路→復路の順）
     * @param array<int, array{id:int, name:string, color:string}> $businesses 事業ID → 事業
     * @param array<string, string>                      $flags_by_date    勤務日 → 勤怠フラグ（出社していない在宅の日は self::REMOTE）
     * @param array<string, int>                         $suggested_by_date 勤務日 → 複数事業の日の最多の事業ID（未設定なら候補、同じ事業が設定済みなら business_is_top）
     * @return array<int, array<string, mixed>>
     */
    public static function rows(string $start, string $end, array $commutes, array $businesses, array $flags_by_date, string $mode, array $suggested_by_date = []): array
    {
        $by_date = [];
        foreach ($commutes as $rec) {
            $by_date[(string) $rec['work_date']][] = $rec;
        }

        $rows = [];
        for ($ts = strtotime($start . ' 00:00:00 UTC'), $last = strtotime($end . ' 00:00:00 UTC'); $ts <= $last; $ts += 86400) {
            $date    = gmdate('Y-m-d', $ts);
            $weekday = (int) gmdate('w', $ts);

            foreach ($by_date[$date] ?? [null] as $rec) {
                $row = [
                    'date'          => $date,
                    'weekday'       => $weekday,
                    'is_weekend'    => $weekday === 0 || $weekday === 6,
                    'record'        => $rec,
                    'content'       => null,
                    'distance'      => null,
                    'amount'        => null,
                    'business'      => null,
                    'business_unset' => false,
                    'suggested_business_id' => null,
                    'business_is_top' => false, // 複数事業の日で、時間が最多の事業が入っている（4ac）
                    'is_zero'       => false,
                    'zero_label'    => null,
                    'leg'           => null,   // 'outbound'（往路）| 'inbound'（復路）| null（分けていない）
                    'can_split'     => false,  // 「往路・復路で事業を分ける」を出せるか
                ];

                if ($rec !== null) {
                    $type = (string) $rec['commute_type'] === 'one_way' ? 'one_way' : 'round_trip';
                    $leg  = in_array($rec['commute_leg'] ?? null, ['outbound', 'inbound'], true) ? (string) $rec['commute_leg'] : null;
                    $row['leg']      = $leg;
                    $row['content']  = $leg === 'outbound' ? '通勤（往路）' : ($leg === 'inbound' ? '通勤（復路）' : ($type === 'one_way' ? '通勤（片道）' : '通勤（往復）'));
                    $row['distance'] = ExpenseCalculator::commute_distance((float) $rec['distance_km'], $type, $mode);
                    $row['amount']   = (int) $rec['amount'];
                    $bid             = $rec['business_id'] !== null ? (int) $rec['business_id'] : 0;
                    $row['business'] = $bid > 0 ? ($businesses[$bid] ?? ['id' => $bid, 'name' => '（削除された事業）', 'color' => '#999999']) : null;
                    $row['business_unset'] = $bid === 0;
                    if ($bid === 0 && isset($suggested_by_date[$date])) {
                        $row['suggested_business_id'] = (int) $suggested_by_date[$date];
                    }
                    $row['business_is_top'] = $bid > 0 && (int) ($suggested_by_date[$date] ?? 0) === $bid;
                    if ((int) $rec['is_zero_suppressed'] === 1) {
                        $row['is_zero']    = true;
                        $reason            = self::ZERO_REASON[$flags_by_date[$date] ?? ''] ?? null;
                        $row['zero_label'] = $reason !== null ? "※{$reason}（0円処理）" : '※0円処理';
                    }
                    $row['can_split'] = $leg === null && $type === 'round_trip' && !$row['is_zero'];
                }
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * 事業別の集計（参考）と月合計。事業未設定は business_id 0 にまとめる。
     * 並びは事業マスタの順（$businesses の並び）、未設定は最後。
     *
     * @param array<int, array<string, mixed>> $rows rows() の結果
     * @param array<int, array{id:int, name:string, color:string}> $businesses
     * @return array{by_business: array<int, array{id:int, name:string, color:?string, amount:int, days:int}>, total_amount:int, total_days:int, unset_days:int, no_price_days:int}
     */
    public static function summary(array $rows, array $businesses): array
    {
        $acc   = [];
        $total = 0;
        $dates = [];      // 日数は重複しない日で数える（往路・復路に分けた日を2日と数えない）
        $unset_dates = [];
        $no_price    = []; // 単価が無くて0円の日（A12）
        $seen  = [];
        foreach ($rows as $row) {
            if ($row['record'] === null) {
                continue;
            }
            $key = $row['business'] !== null ? (int) $row['business']['id'] : 0;
            $acc[$key] ??= ['amount' => 0, 'days' => 0];
            $acc[$key]['amount'] += (int) $row['amount'];
            if (!isset($seen[$key][$row['date']])) {
                $seen[$key][$row['date']] = true;
                $acc[$key]['days']++;
            }
            // 0円処理の日（有給など）は提出チェック（SubmitCheck::unset_dates）と同じく数えない（修正管理表 A45）
            if ($key === 0 && empty($row['is_zero'])) {
                $unset_dates[$row['date']] = true;
            }
            if (empty($row['is_zero']) && isset($row['record']['unit_price']) && (float) $row['record']['unit_price'] <= 0 && (float) $row['record']['distance_km'] > 0) {
                $no_price[$row['date']] = true;
            }
            $total += (int) $row['amount'];
            $dates[$row['date']] = true;
        }
        $days = count($dates);

        $by = [];
        foreach ($businesses as $id => $b) {
            if (isset($acc[$id])) {
                $by[$id] = ['id' => $id, 'name' => $b['name'], 'color' => $b['color']] + $acc[$id];
            }
        }
        foreach ($acc as $id => $a) { // マスタに無い事業ID
            if ($id !== 0 && !isset($by[$id])) {
                $by[$id] = ['id' => $id, 'name' => '（削除された事業）', 'color' => '#999999'] + $a;
            }
        }
        if (isset($acc[0])) {
            $by[0] = ['id' => 0, 'name' => '未設定', 'color' => null] + $acc[0];
        }

        return ['by_business' => $by, 'total_amount' => $total, 'total_days' => $days, 'unset_days' => count($unset_dates), 'no_price_days' => count($no_price)];
    }

    public static function weekday_label(int $weekday): string
    {
        return ['日', '月', '火', '水', '木', '金', '土'][$weekday] ?? '';
    }
}
