<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

/**
 * 集計表タブ（月次総括表。03 §4.1）に出す、交通費・車両借り上げの事業別内訳（04 §3.4）。
 * DB/WPに触れない純粋関数。事業の並びは事業マスタ順、マスタに無い事業は最後、未設定は一番最後。
 */
final class StatementExpensesCalculator
{
    /**
     * @param array<int, array<string, mixed>> $records 通勤または車両借り上げのレコード（business_id・amount）
     * @param array<int, array{id:int, name:string, color:string}> $businesses 事業ID → 事業（マスタ順）
     * @return array{rows: array<int, array{name:string, color:?string, amount:int, count:int}>, total:int, unset_count:int}
     */
    public static function by_business(array $records, array $businesses): array
    {
        $acc = [];
        foreach ($records as $r) {
            $bid = $r['business_id'] !== null ? (int) $r['business_id'] : 0;
            $acc[$bid] ??= ['amount' => 0, 'count' => 0];
            $acc[$bid]['amount'] += (int) $r['amount'];
            $acc[$bid]['count']++;
        }

        $order = array_keys($businesses);
        foreach (array_keys($acc) as $bid) {
            if ($bid !== 0 && !in_array($bid, $order, true)) {
                $order[] = $bid;
            }
        }
        $order[] = 0;

        $rows  = [];
        $total = 0;
        foreach ($order as $bid) {
            if (!isset($acc[$bid])) {
                continue;
            }
            if ($bid === 0) {
                $meta = ['name' => '事業未設定', 'color' => null];
            } else {
                $meta = $businesses[$bid] ?? ['name' => '（削除された事業）', 'color' => '#999999'];
            }
            $rows[] = ['name' => $meta['name'], 'color' => $meta['color'], 'amount' => $acc[$bid]['amount'], 'count' => $acc[$bid]['count']];
            $total += $acc[$bid]['amount'];
        }

        return ['rows' => $rows, 'total' => $total, 'unset_count' => $acc[0]['count'] ?? 0];
    }

    /**
     * スナップショット（wp_monthly_summary.snapshot_travel）に保存するJSON。
     * 形：{"version":1,"commute":{rows,total,unset_count},"vehicle":{rows,total,unset_count}}
     *
     * @param array{commute: array<string, mixed>, vehicle: array<string, mixed>} $expenses by_business() を通勤・借り上げ別に並べたもの
     */
    public static function encode_snapshot(array $expenses): string
    {
        return (string) json_encode(
            ['version' => 1, 'commute' => $expenses['commute'], 'vehicle' => $expenses['vehicle']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * スナップショットのJSONを集計表用の形に戻す。壊れている・形が違うときは null（呼び出し側は実データから計算する）。
     *
     * @return array{commute: array<string, mixed>, vehicle: array<string, mixed>}|null
     */
    public static function decode_snapshot(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1) {
            return null;
        }
        $out = [];
        foreach (['commute', 'vehicle'] as $kind) {
            $b = $data[$kind] ?? null;
            if (!is_array($b) || !isset($b['rows'], $b['total']) || !is_array($b['rows']) || !is_int($b['total'])) {
                return null;
            }
            foreach ($b['rows'] as $r) {
                if (!is_array($r) || !isset($r['name'], $r['amount'], $r['count']) || !array_key_exists('color', $r)) {
                    return null;
                }
            }
            $out[$kind] = ['rows' => array_values($b['rows']), 'total' => $b['total'], 'unset_count' => (int) ($b['unset_count'] ?? 0)];
        }
        return $out;
    }
}
