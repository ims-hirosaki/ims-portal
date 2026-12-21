<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 付与と取得から、ある日（基準日）時点の残日数・付与ごとの内訳・期限切れを出す（09 §4.2・§4.3）。純粋関数。
 *
 * 計算の単位は30分（「単位」）。1日 = 1日分の時間数 × 2 単位、半日 = 1日分の時間数 単位、1時間 = 2 単位。
 * 1日分の時間数は HourlyAllowanceCalculator::day_hours()（所定労働時間の1時間未満を切り上げ。§2.4）。
 *
 * ・日付の古い順に、その日の「期限切れ → 付与 → 取得」の順で進める。
 * ・取得は有効期限が早い付与から使う（繰越分が先。§9 #5）。
 * ・足りない分はマイナス（借り）として持ち、次の付与から先に差し引く（§4.3）。
 * ・退職日（$end_date）の翌日以降を基準日にすると、残りは0として扱う（§4.3・§9 #11）。
 *
 * 簡略化：1日分の時間数は、計算する時点の値を全期間に使う（所定労働時間の変更履歴を持っていないため）。
 */
final class BalanceCalculator
{
    /**
     * @param array<int, array<string, mixed>> $grants  付与（id・grant_date・expires_on・granted_days・granted_hours。voided_at があれば使わない）
     * @param array<int, array<string, mixed>> $usages  取得（LeaveUsage::from_attendance_rows の形）
     * @param string                           $as_of   基準日（この日の取得までを数える）
     * @param int                              $day_hours 1日分の時間数（1以上）
     * @param string                           $end_date 退職日（'' なら無し）
     * @return array<string, mixed>
     */
    public static function calculate(array $grants, array $usages, string $as_of, int $day_hours, string $end_date = ''): array
    {
        $day_hours = max(1, $day_hours);
        $day_units = $day_hours * 2;

        // 付与（取り消し・0日のものは使わない）
        $slots = [];
        foreach ($grants as $g) {
            if (!empty($g['voided_at'])) {
                continue;
            }
            $units = (int) round((float) ($g['granted_days'] ?? 0) * $day_units) + (int) ($g['granted_hours'] ?? 0) * 2;
            if ($units <= 0) {
                continue;
            }
            $slots[] = [
                'id'          => (int) ($g['id'] ?? 0),
                'grant_date'  => (string) $g['grant_date'],
                'expires_on'  => (string) $g['expires_on'],
                'granted'     => $units,
                'used'        => 0,
                'debt_paid'   => 0,
                'expired'     => 0,
                'left'        => $units,
                'added'       => false,
                'is_expired'  => false,
            ];
        }
        usort($slots, static fn(array $a, array $b): int => [$a['expires_on'], $a['grant_date'], $a['id']] <=> [$b['expires_on'], $b['grant_date'], $b['id']]);

        $retired = $end_date !== '' && $as_of > $end_date;
        $limit   = $retired ? $end_date : $as_of; // この日までの出来事を数える

        // 取得（基準日・退職日までのもの）
        $taken = [];
        $scheduled_units = 0; // 基準日より後の取得（決裁済みの先の予定）
        foreach ($usages as $u) {
            $units = self::usage_units($u, $day_hours);
            if ($units <= 0) {
                continue;
            }
            if ((string) $u['date'] > $limit) {
                if (!$retired) {
                    $scheduled_units += $units;
                }
                continue;
            }
            $taken[] = ['date' => (string) $u['date'], 'kind' => (string) $u['kind'], 'units' => $units, 'from' => [], 'shortage' => 0];
        }
        usort($taken, static fn(array $a, array $b): int => strcmp($a['date'], $b['date']));

        // 出来事の日付（付与日・期限切れの日＝有効期限の翌日・取得日）
        $dates = [];
        foreach ($slots as $s) {
            $dates[$s['grant_date']] = true;
            $dates[DateMath::add_days($s['expires_on'], 1)] = true;
        }
        foreach ($taken as $t) {
            $dates[$t['date']] = true;
        }
        $dates[$limit] = true;
        $dates = array_keys(array_filter($dates, static fn($v, $d): bool => $d <= $limit, ARRAY_FILTER_USE_BOTH));
        sort($dates);

        $debt = 0;
        $ti   = 0;
        foreach ($dates as $day) {
            // 1) 期限切れ（有効期限が前日までのもの）
            foreach ($slots as &$s) {
                if ($s['added'] && !$s['is_expired'] && $s['expires_on'] < $day) {
                    $s['expired']    = $s['left'];
                    $s['left']       = 0;
                    $s['is_expired'] = true;
                }
            }
            unset($s);
            // 2) 付与（借りがあれば先に差し引く）
            foreach ($slots as &$s) {
                if (!$s['added'] && $s['grant_date'] <= $day && $s['expires_on'] >= $day) {
                    $s['added'] = true;
                    $pay = min($debt, $s['left']);
                    $s['debt_paid'] = $pay;
                    $s['left'] -= $pay;
                    $debt -= $pay;
                } elseif (!$s['added'] && $s['expires_on'] < $day) {
                    $s['added'] = true; // 計算を始める前に期限が切れている付与
                    $s['expired'] = $s['left'];
                    $s['left'] = 0;
                    $s['is_expired'] = true;
                }
            }
            unset($s);
            // 3) 取得（有効期限が早い付与から）
            while ($ti < count($taken) && $taken[$ti]['date'] === $day) {
                $need = $taken[$ti]['units'];
                foreach ($slots as &$s) {
                    if ($need <= 0) {
                        break;
                    }
                    if (!$s['added'] || $s['is_expired'] || $s['left'] <= 0) {
                        continue;
                    }
                    $take = min($need, $s['left']);
                    $s['left'] -= $take;
                    $s['used'] += $take;
                    $taken[$ti]['from'][$s['id']] = ($taken[$ti]['from'][$s['id']] ?? 0) + $take;
                    $need -= $take;
                }
                unset($s);
                if ($need > 0) {
                    $taken[$ti]['shortage'] = $need;
                    $debt += $need;
                }
                $ti++;
            }
        }

        $remaining  = 0;
        $next_expiry = null;
        $grants_out = [];
        foreach ($slots as $s) {
            $status = !$s['added'] ? 'future' : ($s['is_expired'] ? 'expired' : 'active');
            if ($status === 'active') {
                $remaining += $s['left'];
                if ($s['left'] > 0 && $next_expiry === null) {
                    $next_expiry = ['date' => $s['expires_on'], 'units' => $s['left'], 'grant_id' => $s['id']];
                }
            }
            $grants_out[] = [
                'id'         => $s['id'],
                'grant_date' => $s['grant_date'],
                'expires_on' => $s['expires_on'],
                'granted'    => $s['granted'],
                'used'       => $s['used'],
                'debt_paid'  => $s['debt_paid'],
                'expired'    => $s['expired'],
                'remaining'  => $status === 'active' ? $s['left'] : 0,
                'status'     => $status,
            ];
        }
        $remaining -= $debt;

        $at_retirement = null;
        if ($retired) {
            $at_retirement = $remaining; // 管理簿に残す退職日時点の残り
            $remaining     = 0;
            $next_expiry   = null;
        }

        return [
            'day_hours'       => $day_hours,
            'remaining'       => $remaining,
            'debt'            => $debt,
            'used'            => array_sum(array_column($taken, 'units')),
            'expired'         => array_sum(array_column($grants_out, 'expired')),
            'scheduled'       => $scheduled_units,
            'next_expiry'     => $next_expiry,
            'grants'          => $grants_out,
            'usages'          => $taken,
            'retired'         => $retired,
            'at_retirement'   => $at_retirement,
        ];
    }

    /** 取得1件の単位数。 */
    public static function usage_units(array $usage, int $day_hours): int
    {
        return match ((string) ($usage['kind'] ?? '')) {
            LeaveUsage::FULL   => $day_hours * 2,
            LeaveUsage::HALF   => $day_hours,
            LeaveUsage::HOURLY => max(0, (int) ($usage['hours'] ?? 0)) * 2,
            default            => 0,
        };
    }

    /**
     * 単位数を「日」と「時間」に分ける。1日に満たない分は時間で出す（例：3日と5時間）。
     * ちょうど半日だけ余るときは 0.5日 にする（例：3.5日）。マイナスは符号を negative に出す。
     *
     * @return array{days:float, hours:float, negative:bool}
     */
    public static function split(int $units, int $day_hours): array
    {
        $day_hours = max(1, $day_hours);
        $day_units = $day_hours * 2;
        $negative  = $units < 0;
        $abs       = abs($units);
        $days      = intdiv($abs, $day_units);
        $rest      = $abs - $days * $day_units;
        if ($rest === $day_hours) { // ちょうど半日
            return ['days' => $days + 0.5, 'hours' => 0.0, 'negative' => $negative];
        }
        return ['days' => (float) $days, 'hours' => $rest / 2, 'negative' => $negative];
    }

    /** 「12日と3時間」「0.5日」「−1日」「0日」の形の文字列。 */
    public static function label(int $units, int $day_hours): string
    {
        $p = self::split($units, $day_hours);
        $days  = rtrim(rtrim(number_format($p['days'], 1, '.', ''), '0'), '.');
        $hours = rtrim(rtrim(number_format($p['hours'], 1, '.', ''), '0'), '.');
        if ($p['hours'] > 0) {
            $text = ($p['days'] > 0 ? $days . '日と' : '') . $hours . '時間';
        } else {
            $text = $days . '日';
        }
        return ($p['negative'] ? '−' : '') . $text;
    }
}
