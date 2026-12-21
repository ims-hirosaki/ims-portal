<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給休暇の申請（05）を残日数・時間休の上限と突き合わせる（09 §6。Phase 5z-9）。純粋関数。
 *
 * 取得はどれも LeaveUsage の形（date・kind・hours）。
 * ・existing … 勤怠フラグから作った取得（決裁済み。先の日付の分も含む）
 * ・pending  … 本人の審査中・差し戻しの申請の分（05 がフィルタ ims_paid_leave_pending で寄与）
 * ・request  … 今回の申請の分
 */
final class LeaveRequestCalculator
{
    /**
     * 申請した後の残り（決裁済み・申請中・今回の申請をすべて取った後の、いちばん先の日の時点）と、足りない分・時間休の上限。
     * 有効期限が先に切れなければ、申請画面の「いま申請できる残り」− 今回の申請 と同じになる。
     * 足りない分は、決裁済み・申請中・今回の申請を日付順に古い付与から引いたとき、今回の申請を足したことで増える不足（有効期限が切れる分も見る）。
     *
     * @param array<int, array<string, mixed>> $grants
     * @param array<int, array<string, mixed>> $existing
     * @param array<int, array<string, mixed>> $pending
     * @param array<int, array<string, mixed>> $request
     * @return array{after:int, after_label:string, request_label:string, shortage:int, warning:?string, hourly_error:?string}
     */
    public static function evaluate(array $grants, array $existing, array $pending, array $request, string $today, int $day_hours, string $end_date = ''): array
    {
        $base      = array_merge($existing, $pending);
        $req_units = 0;
        $last      = $today;
        foreach (array_merge($base, $request) as $u) {
            $last = max($last, (string) $u['date']);
        }
        foreach ($request as $r) {
            $req_units += BalanceCalculator::usage_units($r, $day_hours);
        }
        // 足りない分：決裁済み・申請中・今回の申請をすべて取ったとき、今回の申請を足したことで増える不足（有効期限も見る）
        $shortage = max(0, min($req_units, self::shortage($grants, array_merge($base, $request), $last, $day_hours, $end_date) - self::shortage($grants, $base, $last, $day_hours, $end_date)));
        // 申請後の残り：決裁済み・申請中・今回の申請をすべて取った後（いちばん先の日の時点。それまでに切れる分も引く）
        $after = (int) BalanceCalculator::calculate($grants, self::sorted(array_merge($base, $request)), $last, $day_hours, $end_date)['remaining'];

        $hourly_error = null;
        $acc          = $base;
        foreach (self::sorted($request) as $r) {
            if (($r['kind'] ?? '') === LeaveUsage::HOURLY) {
                $hourly_error = HourlyAllowanceCalculator::error($grants, $acc, (string) $r['date'], (int) $r['hours'], $day_hours);
                if ($hourly_error !== null) {
                    break;
                }
            }
            $acc[] = $r;
        }

        return [
            'after'         => $after,
            'after_label'   => BalanceCalculator::label($after, $day_hours),
            'request_label' => BalanceCalculator::label($req_units, $day_hours),
            'shortage'      => $shortage,
            'warning'       => $shortage > 0
                ? sprintf('有給の残りが %s 足りません。このまま申請すると、残日数がマイナスになります（足りない分は次に付与される有給から差し引きます）。', BalanceCalculator::label($shortage, $day_hours))
                : null,
            'hourly_error'  => $hourly_error,
        ];
    }

    /**
     * 申請画面に出す、いま申請できる残り（残日数 − 決裁済みの先の予定 − 申請中）と時間休の残り。
     *
     * @param array<int, array<string, mixed>> $grants
     * @param array<int, array<string, mixed>> $existing
     * @param array<int, array<string, mixed>> $pending
     * @return array{remaining:string, scheduled:?string, pending:?string, available:string, available_negative:bool, hourly_remaining:int, hourly_limit:int}
     */
    public static function overview(array $grants, array $existing, array $pending, string $today, int $day_hours, string $end_date = ''): array
    {
        $b         = BalanceCalculator::calculate($grants, self::sorted($existing), $today, $day_hours, $end_date);
        $p_units   = self::units($pending, $day_hours);
        $available = self::available($grants, $existing, $pending, $today, $day_hours, $end_date);
        $hourly    = HourlyAllowanceCalculator::evaluate($grants, array_merge($existing, $pending), $today, $day_hours);
        return [
            'remaining'          => BalanceCalculator::label((int) $b['remaining'], $day_hours),
            'scheduled'          => (int) $b['scheduled'] > 0 ? BalanceCalculator::label((int) $b['scheduled'], $day_hours) : null,
            'pending'            => $p_units > 0 ? BalanceCalculator::label($p_units, $day_hours) : null,
            'available'          => BalanceCalculator::label($available, $day_hours),
            'available_negative' => $available < 0,
            'hourly_remaining'   => (int) $hourly['remaining_hours'],
            'hourly_limit'       => (int) $hourly['limit_hours'],
        ];
    }

    /** 残日数 − 決裁済みでこれから取る予定 − 申請中（30分単位） */
    private static function available(array $grants, array $existing, array $pending, string $today, int $day_hours, string $end_date): int
    {
        $b = BalanceCalculator::calculate($grants, self::sorted($existing), $today, $day_hours, $end_date);
        return (int) $b['remaining'] - (int) $b['scheduled'] - self::units($pending, $day_hours);
    }

    /** 取得のうち、付与から引けなかった分の合計（30分単位） */
    private static function shortage(array $grants, array $usages, string $as_of, int $day_hours, string $end_date): int
    {
        $b = BalanceCalculator::calculate($grants, self::sorted($usages), $as_of, $day_hours, $end_date);
        return (int) array_sum(array_column((array) $b['usages'], 'shortage'));
    }

    /** @param array<int, array<string, mixed>> $usages */
    private static function units(array $usages, int $day_hours): int
    {
        $n = 0;
        foreach ($usages as $u) {
            $n += BalanceCalculator::usage_units($u, $day_hours);
        }
        return $n;
    }

    /**
     * @param array<int, array<string, mixed>> $usages
     * @return array<int, array<string, mixed>>
     */
    private static function sorted(array $usages): array
    {
        usort($usages, static fn(array $a, array $b): int => strcmp((string) $a['date'], (string) $b['date']));
        return $usages;
    }
}
