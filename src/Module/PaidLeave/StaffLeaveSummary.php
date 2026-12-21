<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員本人に見せる有給の内容（09 §5.1。Phase 5z-8）。純粋関数。
 *
 * PaidLeaveStatusService の結果（EmployeeLeaveStatus に grants・terms を足したもの）から、勤怠画面の「有給」タブと
 * ダッシュボードの「有給」タイルのバッジに出すものを作る。
 * ・取り消した付与は本人には見せない（人事担当者の詳細・管理簿には残る）。
 * ・次の付与は日付だけ（見込み）。日数は付与されるまで出さない。
 */
final class StaffLeaveSummary
{
    /**
     * @param array<string, mixed>             $status   PaidLeaveStatusService::for_users() の1人分
     * @param array<string, mixed>             $settings PaidLeaveSettings::get()
     * @param array<int, array<string, mixed>> $due      DueGrantCalculator::due() の結果（確認待ちの付与を出すため）
     * @return array<string, mixed>
     */
    public static function build(array $status, array $settings, array $due, string $today): array
    {
        $b     = $status['balance'];
        $dh    = (int) $status['day_hours'];
        $terms = $status['terms'];

        $grants = [];
        foreach ((array) $status['grants'] as $g) {
            if (!empty($g['voided_at'])) {
                continue;
            }
            $none     = (float) $g['granted_days'] <= 0 && (int) $g['granted_hours'] <= 0;
            $grants[] = [
                'date'       => (string) $g['grant_date'],
                'type'       => EmployeeLeaveStatus::grant_type_label((string) $g['grant_type']),
                'amount'     => EmployeeLeaveStatus::amount_label((float) $g['granted_days'], (int) $g['granted_hours']),
                'expires_on' => $none ? '' : (string) $g['expires_on'],
                'future'     => (string) $g['grant_date'] > $today,
            ];
        }
        $grants = array_reverse($grants); // 新しい順

        $usages = [];
        foreach ((array) $status['usages'] as $u) {
            $usages[] = ['date' => (string) $u['date'], 'label' => EmployeeLeaveStatus::usage_label($u), 'scheduled' => (string) $u['date'] > $today];
        }
        $usages = array_reverse($usages);

        $five = null;
        $cur  = $status['five']['current'] ?? null;
        if (is_array($cur)) {
            $five = [
                'state'     => $cur['met'] ? 'met' : (!empty($cur['notice_due']) ? 'notice' : 'todo'),
                'required'  => EmployeeLeaveStatus::days_label((float) $cur['required']),
                'taken'     => EmployeeLeaveStatus::days_label((float) $cur['taken']),
                'shortfall' => EmployeeLeaveStatus::days_label((float) $cur['shortfall']),
                'end'       => (string) $cur['end'],
            ];
        }

        $pending = [];
        foreach ($due as $d) {
            if (!empty($d['ready'])) {
                $pending[] = (string) $d['date'];
            }
        }
        $next = null;
        if ($terms['hire_date'] !== '' && (string) ($settings['start_date'] ?? '') !== '') {
            $n = GrantScheduleCalculator::next_on_or_after($terms['hire_date'], $settings, DateMath::add_days($today, 1));
            if ($n !== null && ($terms['end_date'] === '' || $n['date'] <= $terms['end_date'])) {
                $next = $n['date'];
            }
        }

        return [
            'started'    => (string) ($settings['start_date'] ?? '') !== '' && ($grants !== [] || $terms['hire_date'] !== ''),
            'remaining'  => BalanceCalculator::label((int) $b['remaining'], $dh),
            'negative'   => (int) $b['remaining'] < 0,
            'scheduled'  => (int) $b['scheduled'] > 0 ? BalanceCalculator::label((int) $b['scheduled'], $dh) : null,
            'expiry'     => $b['next_expiry'] ? ['date' => (string) $b['next_expiry']['date'], 'amount' => BalanceCalculator::label((int) $b['next_expiry']['units'], $dh)] : null,
            'next_grant' => $next,
            'pending'    => $pending,
            'five'       => $five,
            'hourly'     => ['remaining' => (int) $status['hourly']['remaining_hours'], 'limit' => (int) $status['hourly']['limit_hours']],
            'retired'    => (bool) $b['retired'],
            'grants'     => $grants,
            'usages'     => $usages,
        ];
    }

    /**
     * ダッシュボードの「有給」タイルのバッジ（09 §5.1）。残日数を出す。年5日のお知らせ中・期限切れ、残日数がマイナスのときは金。
     * 管理が始まっていない人（付与の記録が無い）には出さない。
     *
     * @param array<string, mixed> $status PaidLeaveStatusService::for_users() の1人分
     * @return array{text:string, tone:string}|null
     */
    public static function tile_badge(array $status): ?array
    {
        $active = array_filter((array) $status['grants'], static fn(array $g): bool => empty($g['voided_at']));
        if ($active === []) {
            return null;
        }
        $remaining = (int) $status['balance']['remaining'];
        $warn      = $status['five_state'] !== EmployeeLeaveStatus::FIVE_OK || $remaining < 0;
        return [
            'text' => '残' . BalanceCalculator::label($remaining, (int) $status['day_hours']),
            'tone' => $warn ? 'warning' : 'neutral',
        ];
    }
}
