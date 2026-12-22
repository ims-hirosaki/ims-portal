<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

/**
 * ガソリン単価の変更時の入力チェックと再計算の計画（04 §2.1）。DB/WPに触れない純粋関数。
 *
 * 組織共通単価は「明細の月度」で決める（4aa。ユーザー確認済み）：その月度以前に適用開始された単価のうち、
 * 適用開始月がいちばん新しいもの（同じ適用開始月なら後から登録したもの）を使う。来月分の予約登録もできる。
 *
 * 再計算の対象：適用開始月（月度）から、すでに登録されている「より後の適用開始月」の前の月度までの交通費・借上げ明細
 * （それ以降の月度は、後の単価がそのまま使われるので変えない）。
 * ただし次は変えない：
 * ・確定済み（confirmed）の月度に属する明細（§2.1・§7.1）
 * ・社員個別の交通費単価（01）を持つ社員の明細（ユーザー確認済み。組織共通単価は個別単価のない社員にだけ効く）
 * 「月度」は 03 の年月ラベル（締め日設定に従う）で判定する。呼び出し側が $label_for で渡す。
 */
final class GasolinePriceCalculator
{
    /** 単価の入力値を '27.50' 形式にする。0以下・桁あふれ・数値でない場合は null。 */
    public static function normalize_price(string $raw): ?string
    {
        $raw = trim(mb_convert_kana($raw, 'n'));
        if (!preg_match('/^\d{1,4}(\.\d{1,2})?$/', $raw)) {
            return null;
        }
        $value = (float) $raw;
        return $value > 0 ? number_format($value, 2, '.', '') : null;
    }

    /** 適用開始月 'YYYY-MM' の形式チェック。正しければそのまま、違えば null。 */
    public static function normalize_apply_from(string $raw): ?string
    {
        $raw = trim($raw);
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $raw) ? $raw : null;
    }

    /**
     * 月度 $year_month に使う組織共通単価（'27.50' 形式）。該当する履歴が無ければ null。
     *
     * @param array<int, array<string, mixed>> $history 変更履歴（id・unit_price・apply_from）。順不同
     */
    public static function price_for_month(array $history, string $year_month): ?string
    {
        $best = self::effective_row($history, $year_month);
        return $best !== null ? number_format((float) $best['unit_price'], 2, '.', '') : null;
    }

    /**
     * 適用開始月 $apply_from の変更が効く範囲の終わり＝すでに登録されている、より後の適用開始月のうち最も早いもの。
     * 無ければ null（上限なし）。再計算はこの月度の手前までにする。
     *
     * @param array<int, array<string, mixed>> $history
     */
    public static function next_apply_from(array $history, string $apply_from): ?string
    {
        $next = null;
        foreach ($history as $row) {
            $from = (string) $row['apply_from'];
            if ($from > $apply_from && ($next === null || $from < $next)) {
                $next = $from;
            }
        }
        return $next;
    }

    /**
     * 予約中の単価（月度 $year_month より後に適用開始されるもの）。適用開始月の早い順。
     * 同じ適用開始月が複数あれば、後から登録したものだけ。
     *
     * @param array<int, array<string, mixed>> $history
     * @return array<int, array{apply_from:string, unit_price:string}>
     */
    public static function reservations(array $history, string $year_month): array
    {
        $by_month = [];
        foreach ($history as $row) {
            $from = (string) $row['apply_from'];
            if ($from > $year_month && (!isset($by_month[$from]) || (int) $row['id'] > (int) $by_month[$from]['id'])) {
                $by_month[$from] = $row;
            }
        }
        ksort($by_month);
        $list = [];
        foreach ($by_month as $from => $row) {
            $list[] = ['apply_from' => (string) $from, 'unit_price' => number_format((float) $row['unit_price'], 2, '.', '')];
        }
        return $list;
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @return array<string, mixed>|null
     */
    private static function effective_row(array $history, string $year_month): ?array
    {
        $best = null;
        foreach ($history as $row) {
            $from = (string) $row['apply_from'];
            if ($from > $year_month) {
                continue;
            }
            if ($best === null || $from > (string) $best['apply_from'] || ($from === (string) $best['apply_from'] && (int) $row['id'] > (int) $best['id'])) {
                $best = $row;
            }
        }
        return $best;
    }

    /**
     * 明細を読み込む範囲の開始日。月度が前月にずれる締め日設定でも取りこぼさないよう、前月1日から読む
     * （範囲外の月度は plan() が除く）。
     */
    public static function scan_start_date(string $apply_from): string
    {
        return gmdate('Y-m-01', (int) strtotime($apply_from . '-01 -1 month'));
    }

    /**
     * 再計算の計画を作る。
     *
     * @param array<int, array<string, mixed>> $rows       id・user_id・work_date・expense_type・commute_type・distance_km・is_round_trip・is_zero_suppressed
     * @param array<string, true>              $confirmed  確定済みの月度（キーは "社員ID|YYYY-MM"）
     * @param callable(string): string         $label_for  勤務日 → 月度ラベル 'YYYY-MM'
     * @param array<int|string, true>          $individual_users 社員個別の単価を持つ社員ID。日ごとに違うときは "社員ID|YYYY-MM-DD"
     * @param string|null                      $until      この月度以降は対象外（next_apply_from() の結果。null なら上限なし）
     * @return array{updates: array<int, array{id:int, unit_price:string, amount:int}>, months: string[], users: int, skipped_confirmed: int, skipped_individual: int, individual_users: int, until: ?string}
     */
    public static function plan(array $rows, array $confirmed, string $apply_from, string $unit_price, string $mode, callable $label_for, array $individual_users = [], ?string $until = null): array
    {
        $updates = [];
        $months  = [];
        $users   = [];
        $skipped = 0;
        $skipped_individual = 0;
        $skipped_users      = [];
        $price   = (float) $unit_price;

        foreach ($rows as $row) {
            $label = $label_for((string) $row['work_date']);
            if ($label < $apply_from || ($until !== null && $label >= $until)) {
                continue;
            }
            $user_id = (int) $row['user_id'];
            if (isset($confirmed[$user_id . '|' . $label])) {
                $skipped++;
                continue;
            }
            if (isset($individual_users[$user_id]) || isset($individual_users[$user_id . '|' . $row['work_date']])) {
                $skipped_individual++;
                $skipped_users[$user_id] = true;
                continue;
            }

            $distance = (float) $row['distance_km'];
            if ((int) $row['is_zero_suppressed'] === 1) {
                $amount = 0; // 有給日などの0円処理は単価が変わっても0円のまま
            } elseif ($row['expense_type'] === 'commute') {
                $amount = ExpenseCalculator::commute_amount($distance, (string) $row['commute_type'], $price, $mode);
            } else {
                $amount = ExpenseCalculator::vehicle_amount($distance, (int) $row['is_round_trip'] === 1, $price, $mode);
            }

            $updates[]       = ['id' => (int) $row['id'], 'unit_price' => $unit_price, 'amount' => $amount];
            $months[$label]  = true;
            $users[$user_id] = true;
        }

        $month_list = array_keys($months);
        sort($month_list);

        return [
            'updates'            => $updates,
            'months'             => $month_list,
            'users'              => count($users),
            'skipped_confirmed'  => $skipped,
            'skipped_individual' => $skipped_individual,
            'individual_users'   => count($skipped_users),
            'until'              => $until,
        ];
    }
}
