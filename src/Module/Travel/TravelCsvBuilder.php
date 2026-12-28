<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

/**
 * 交通費・車両借り上げのCSV（04 §4.2「Excel / CSV ダウンロード：日別・事業別の集計データ」）の行を組み立てる純粋ロジック。
 * DB/WPに触れない。
 *
 * 2種類：
 * ・明細（日別）… 1行＝通勤または車両借り上げ1件
 * ・事業別の集計 … 社員 × 事業 × 区分ごとの件数と金額
 * Excelでそのまま開けるよう、UTF-8（BOM付き）・改行はCR+LF。
 * Excelはセルの先頭が「=」「+」「-」「@」だと数式として実行してしまうため、
 * 利用者が入力する文字（出発地・目的地・事業名など）は先頭に「'」を付けて文字として扱わせる。
 */
final class TravelCsvBuilder
{
    public const DETAIL_HEADERS = ['社員番号', '氏名', '月度', '日付', '区分', '事業コード', '事業名', '出発地', '目的地', '往復・片道', '距離(km)', '単価(円/km)', '金額(円)', '備考'];
    public const SUMMARY_HEADERS = ['社員番号', '氏名', '月度', '区分', '事業コード', '事業名', '件数', '金額(円)'];

    /**
     * 明細の1行。
     *
     * @param array<string, mixed> $record  wp_travel_expenses の1行
     * @param array{code:string, name:string} $user
     * @param array{code:string, name:string}|null $business 事業マスタの行（未設定・マスタに無いなら null）
     * @return array<int, string>
     */
    public static function detail_row(array $record, array $user, string $year_month, ?array $business, string $mode): array
    {
        $is_commute = $record['expense_type'] === 'commute';
        if ($is_commute) {
            $type  = $record['commute_type'] === 'one_way' ? 'one_way' : 'round_trip';
            $leg   = $record['commute_leg'] ?? null;
            $trip  = $leg === 'outbound' ? '往路' : ($leg === 'inbound' ? '復路' : ($type === 'one_way' ? '片道' : '往復'));
            $km    = ExpenseCalculator::commute_distance((float) $record['distance_km'], $type, $mode);
            $note  = (int) $record['is_zero_suppressed'] === 1 ? '0円処理（有給・振替休・在宅）' : '';
        } else {
            $round = (int) $record['is_round_trip'] === 1;
            $trip  = $round ? '往復' : '片道';
            $km    = ExpenseCalculator::vehicle_distance((float) $record['distance_km'], $round, $mode);
            $note  = '';
        }

        return [
            self::text($user['code']),
            self::text($user['name']),
            $year_month,
            (string) $record['work_date'],
            $is_commute ? '通勤' : '車両借り上げ',
            self::text($business['code'] ?? ''),
            self::text($business['name'] ?? ($record['business_id'] === null ? '（未設定）' : '（削除された事業）')),
            self::text((string) ($record['route_from'] ?? '')),
            self::text((string) ($record['route_to'] ?? '')),
            $trip,
            (string) $km,
            number_format((float) $record['unit_price'], 2, '.', ''),
            (string) (int) $record['amount'],
            $note,
        ];
    }

    /**
     * 事業別の集計行（社員 × 区分 × 事業）。事業の並びは $business_order（事業マスタ順）、未設定は最後。
     *
     * @param array<int, array<string, mixed>> $records 1人分・1か月分
     * @param array<int, array{code:string, name:string}> $businesses 事業ID → 事業（マスタ順）
     * @param array{code:string, name:string} $user
     * @return array<int, array<int, string>>
     */
    public static function summary_rows(array $records, array $user, string $year_month, array $businesses): array
    {
        $acc = [];
        foreach ($records as $r) {
            $type = $r['expense_type'] === 'commute' ? 0 : 1; // 通勤 → 車両借り上げの順
            $bid  = $r['business_id'] !== null ? (int) $r['business_id'] : 0;
            $acc[$type][$bid] ??= ['count' => 0, 'amount' => 0];
            $acc[$type][$bid]['count']++;
            $acc[$type][$bid]['amount'] += (int) $r['amount'];
        }
        ksort($acc);

        $order = array_keys($businesses);
        $rows  = [];
        foreach ($acc as $type => $by) {
            $ids = array_merge($order, array_diff(array_keys($by), $order, [0]), [0]);
            foreach ($ids as $bid) {
                if (!isset($by[$bid])) {
                    continue;
                }
                $b = $bid === 0 ? null : ($businesses[$bid] ?? null);
                $rows[] = [
                    self::text($user['code']),
                    self::text($user['name']),
                    $year_month,
                    $type === 0 ? '通勤' : '車両借り上げ',
                    self::text($b['code'] ?? ''),
                    self::text($b['name'] ?? ($bid === 0 ? '（未設定）' : '（削除された事業）')),
                    (string) $by[$bid]['count'],
                    (string) $by[$bid]['amount'],
                ];
            }
        }
        return $rows;
    }

    /**
     * CSV本体（UTF-8・BOM付き・CR+LF）。
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, string>> $rows
     */
    public static function to_csv(array $headers, array $rows): string
    {
        $lines = [self::line($headers)];
        foreach ($rows as $row) {
            $lines[] = self::line($row);
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    /** 利用者が入力した文字をExcelの数式として実行させない（先頭が = + - @ タブ 改行 のとき「'」を付ける）。 */
    public static function text(string $value): string
    {
        return $value !== '' && preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /** @param array<int, string> $fields */
    private static function line(array $fields): string
    {
        $out = [];
        foreach ($fields as $field) {
            $field = (string) $field;
            if (preg_match('/[",\r\n]/', $field)) {
                $field = '"' . str_replace('"', '""', $field) . '"';
            }
            $out[] = $field;
        }
        return implode(',', $out);
    }
}
