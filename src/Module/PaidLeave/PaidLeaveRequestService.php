<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 05（有給休暇の申請）から呼ぶ入口（09 §6。Phase 5z-9）。09 は 05 を知らない。
 *
 * 本人の審査中・差し戻しの申請の分は、フィルタ `ims_paid_leave_pending`（$usages, $user_id, $exclude_approval_id）で 05 から受け取る。
 * 返すのは LeaveUsage の形（date・kind full|half|hourly・hours）の配列。
 *
 * 有給をまだポータルで管理していない人（管理を始めた日が無い、または付与の記録が無い）には何もしない（null を返す）。
 */
final class PaidLeaveRequestService
{
    /**
     * 申請を残日数・時間休の上限と突き合わせる。
     *
     * @param array<int, array<string, mixed>> $request      今回の申請の分（LeaveUsage の形）
     * @param int                              $exclude_id   申請中の分から除く申請（再提出・決裁する申請そのもの）
     * @param bool                             $with_pending 本人のほかの申請中の分も引くか（申請時は引く、決裁時は引かない）
     * @return array<string, mixed>|null LeaveRequestCalculator::evaluate() の結果
     */
    public static function evaluate(int $user_id, array $request, int $exclude_id = 0, bool $with_pending = true): ?array
    {
        $ctx = self::context($user_id, $exclude_id, $with_pending);
        if ($ctx === null || $request === []) {
            return null;
        }
        return LeaveRequestCalculator::evaluate($ctx['grants'], $ctx['existing'], $ctx['pending'], $request, $ctx['today'], $ctx['day_hours'], $ctx['end_date']);
    }

    /**
     * 申請画面に出す、いま申請できる残り。
     *
     * @return array<string, mixed>|null LeaveRequestCalculator::overview() の結果
     */
    public static function overview(int $user_id, int $exclude_id = 0): ?array
    {
        $ctx = self::context($user_id, $exclude_id, true);
        if ($ctx === null) {
            return null;
        }
        return LeaveRequestCalculator::overview($ctx['grants'], $ctx['existing'], $ctx['pending'], $ctx['today'], $ctx['day_hours'], $ctx['end_date']);
    }

    /**
     * 本人の申請中の分（05 から）。管理を始めた日より前の日は数えない。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pending(int $user_id, int $exclude_id = 0): array
    {
        $start = (string) PaidLeaveSettings::get()['start_date'];
        $out   = [];
        foreach ((array) apply_filters('ims_paid_leave_pending', [], $user_id, $exclude_id) as $u) {
            if (is_array($u) && isset($u['date'], $u['kind']) && ($start === '' || (string) $u['date'] >= $start)) {
                $out[] = ['date' => (string) $u['date'], 'kind' => (string) $u['kind'], 'hours' => (int) ($u['hours'] ?? 0)];
            }
        }
        return $out;
    }

    /** @return array{grants:array, existing:array, pending:array, today:string, day_hours:int, end_date:string}|null */
    private static function context(int $user_id, int $exclude_id, bool $with_pending): ?array
    {
        $settings = PaidLeaveSettings::get();
        $start    = (string) $settings['start_date'];
        if ($user_id <= 0 || $start === '') {
            return null;
        }
        $grants = GrantRepository::for_users([$user_id])[$user_id] ?? [];
        if (array_filter($grants, static fn(array $g): bool => empty($g['voided_at'])) === []) {
            return null;
        }
        $hours = (float) get_user_meta($user_id, 'scheduled_work_hours', true) ?: 8.0;
        return [
            'grants'    => $grants,
            'existing'  => LeaveUsage::from_attendance_rows(LeaveUsageRepository::rows_for_users([$user_id], $start)[$user_id] ?? [], $start),
            'pending'   => $with_pending ? self::pending($user_id, $exclude_id) : [],
            'today'     => current_time('Y-m-d'),
            'day_hours' => max(1, HourlyAllowanceCalculator::day_hours((int) round($hours * 60))),
            'end_date'  => PaidLeaveStatusService::terms($user_id)['end_date'],
        ];
    }
}
