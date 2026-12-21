<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ダッシュボードのお知らせ（09 §5.7。Phase 5z-11）。純粋関数。
 *
 * 本人向け：
 * ・年5日に届いていない（付与日から設定の月数が過ぎた。FiveDayObligationCalculator の notice_due）。
 *   決裁済みの先の予定を足せば届くときは、責めずに「予定を入れると届きます」と出す。
 * ・有効期限が近い（期限の1か月前から）。消える日数は、決裁済みの先の予定も古い付与から使ったとして数える。
 * 人事向け：付与日が来たのに、まだ付与（付与しない記録）をしていない人の数。
 */
final class LeaveNoticeCalculator
{
    public const EXPIRY_NOTICE_MONTHS = 1;

    /**
     * 本人向けのお知らせ。
     *
     * @param array<int, array<string, mixed>> $grants 付与（GrantRepository の形）
     * @param array<int, array<string, mixed>> $usages 取得（LeaveUsage の形。先の日付の決裁済みも含む）
     * @param array<string, mixed>             $five   FiveDayObligationCalculator::evaluate() の結果
     * @return array<int, array{kind:string, tone:string, text:string}>
     */
    public static function staff(array $grants, array $usages, array $five, string $today, int $day_hours, string $end_date = ''): array
    {
        if ($end_date !== '' && $today > $end_date) {
            return [];
        }
        $out = [];

        $cur = $five['current'] ?? null;
        if (is_array($cur) && !empty($cur['notice_due'])) {
            $planned = 0.0;
            foreach ($usages as $u) {
                $d = (string) $u['date'];
                if ($d > $today && $d <= (string) $cur['end']) {
                    $planned += LeaveUsage::days_for_five_day_rule($u);
                }
            }
            $short = (float) $cur['shortfall'];
            $end   = self::date_label((string) $cur['end'], $today);
            $out[] = $planned >= $short
                ? ['kind' => 'five', 'tone' => 'info', 'text' => sprintf('年5日の有給：%sまでに、あと %s日 取る必要があります。決裁済みの予定（%s日）を取れば届きます。', $end, EmployeeLeaveStatus::days_label($short), EmployeeLeaveStatus::days_label($planned))]
                : ['kind' => 'five', 'tone' => 'warning', 'text' => sprintf('年5日の有給：%sまでに、あと %s日 取る必要があります（法律で決まっています）。%s早めに申請してください。', $end, EmployeeLeaveStatus::days_label($short), $planned > 0 ? '決裁済みの予定（' . EmployeeLeaveStatus::days_label($planned) . '日）のほかにも、' : '')];
        }

        foreach (self::expiring($grants, $usages, $today, $day_hours, $end_date) as $e) {
            $out[] = ['kind' => 'expiry', 'tone' => 'warning', 'text' => sprintf('%sを過ぎると、%s の有給が消えます（付与日から2年の有効期限）。', self::date_label($e['date'], $today), BalanceCalculator::label($e['units'], $day_hours))];
        }
        return $out;
    }

    /**
     * 期限の1か月前から、期限の日までに使い切れずに消える分（付与ごと。期限の早い順）。
     *
     * @return array<int, array{date:string, units:int, grant_id:int}>
     */
    public static function expiring(array $grants, array $usages, string $today, int $day_hours, string $end_date = ''): array
    {
        usort($usages, static fn(array $a, array $b): int => strcmp((string) $a['date'], (string) $b['date']));
        $out = [];
        foreach ($grants as $g) {
            $exp = (string) ($g['expires_on'] ?? '');
            if (!empty($g['voided_at']) || $exp === '' || $exp < $today || (string) $g['grant_date'] > $today
                || $today < DateMath::add_months($exp, -self::EXPIRY_NOTICE_MONTHS)
                || ($end_date !== '' && $exp > $end_date)) {
                continue;
            }
            // 期限の日の時点（その日まで使える）で、この付与に残っている分
            $b = BalanceCalculator::calculate($grants, $usages, $exp, $day_hours, $end_date);
            foreach ((array) $b['grants'] as $s) {
                if ((int) $s['id'] === (int) $g['id'] && (int) $s['remaining'] > 0) {
                    $out[] = ['date' => $exp, 'units' => (int) $s['remaining'], 'grant_id' => (int) $g['id']];
                }
            }
        }
        usort($out, static fn(array $a, array $b): int => [$a['date'], $a['grant_id']] <=> [$b['date'], $b['grant_id']]);
        return $out;
    }

    /**
     * 人事向け：付与日が来た（今日まで）のに付与していない人の数（DueGrantCalculator::due() の ready の人）。
     *
     * @param array<int, array<string, mixed>> $rows DueGrantService::collect() の rows
     */
    public static function waiting_count(array $rows): int
    {
        $uids = [];
        foreach ($rows as $r) {
            if (!empty($r['entry']['ready'])) {
                $uids[(int) $r['user']->ID] = true;
            }
        }
        return count($uids);
    }

    /** 「2027年3月31日」。今年なら「3月31日」。 */
    public static function date_label(string $date, string $today): string
    {
        $t = strtotime($date);
        if ($t === false) {
            return $date;
        }
        return substr($date, 0, 4) === substr($today, 0, 4) ? date('n月j日', $t) : date('Y年n月j日', $t);
    }
}
