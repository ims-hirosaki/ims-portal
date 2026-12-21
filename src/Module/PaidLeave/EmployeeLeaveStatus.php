<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員1人の有給の状況をまとめる（09 §5.2・§5.5 の一覧・詳細・管理簿で使う）。純粋関数。
 *
 * 付与の記録・勤怠の行・設定・今日の日付などを受け取り、残日数（BalanceCalculator）・年5日（FiveDayObligationCalculator）・
 * 時間休の残り（HourlyAllowanceCalculator）を1つにまとめる。画面・CSV・印刷で同じ結果を使う。
 */
final class EmployeeLeaveStatus
{
    /** 年5日の状態：期限までにまだ届いていない（お知らせの時期を過ぎた） */
    public const FIVE_NOTICE = 'notice';
    /** 年5日の状態：期限を過ぎて届かなかった（直近1年以内に期限が来たもの） */
    public const FIVE_OVERDUE = 'overdue';
    /** 年5日の状態：問題なし（または対象外） */
    public const FIVE_OK = 'ok';

    /**
     * @param array<int, array<string, mixed>> $grants   付与の記録（取り消したものも含めてよい）
     * @param array<int, array<string, mixed>> $rows     勤怠の行（work_date・attendance_flag・hourly_leave_minutes）
     * @param array<string, mixed>             $settings PaidLeaveSettings::get()
     * @param string $today             今日
     * @param int    $scheduled_minutes 1日の所定労働時間（分）
     * @param string $end_date          退職日（'' なら無し）
     * @return array<string, mixed>
     */
    public static function build(array $grants, array $rows, array $settings, string $today, int $scheduled_minutes, string $end_date = ''): array
    {
        $day_hours = max(1, HourlyAllowanceCalculator::day_hours($scheduled_minutes > 0 ? $scheduled_minutes : 480));
        $usages    = LeaveUsage::from_attendance_rows($rows, (string) ($settings['start_date'] ?? ''));
        $balance   = BalanceCalculator::calculate($grants, $usages, $today, $day_hours, $end_date);
        $five      = FiveDayObligationCalculator::evaluate($grants, $usages, $today, (int) ($settings['notice_after_months'] ?? 9), (string) ($settings['start_date'] ?? ''));
        $hourly    = HourlyAllowanceCalculator::evaluate($grants, $usages, $today, $day_hours);

        $last = null;
        foreach ($grants as $g) {
            if (!empty($g['voided_at']) || (string) $g['grant_date'] > $today) {
                continue;
            }
            if ($last === null || [(string) $g['grant_date'], (int) $g['id']] > [(string) $last['grant_date'], (int) $last['id']]) {
                $last = $g;
            }
        }

        return [
            'day_hours'  => $day_hours,
            'usages'     => $usages,
            'balance'    => $balance,
            'five'       => $five,
            'five_state' => self::five_state($five['periods'], $today),
            'hourly'     => $hourly,
            'last_grant' => $last,
        ];
    }

    /**
     * 一覧の色分けに使う年5日の状態。
     *
     * @param array<int, array<string, mixed>> $periods FiveDayObligationCalculator の periods
     */
    public static function five_state(array $periods, string $today): string
    {
        $year_ago = DateMath::add_years($today, -1);
        $state    = self::FIVE_OK;
        foreach ($periods as $p) {
            if (!empty($p['overdue']) && (string) $p['end'] >= $year_ago) {
                return self::FIVE_OVERDUE;
            }
            if (!empty($p['notice_due'])) {
                $state = self::FIVE_NOTICE;
            }
        }
        return $state;
    }

    /** 付与の種別の表示名。 */
    public static function grant_type_label(string $type): string
    {
        return match ($type) {
            GrantRepository::TYPE_STATUTORY => '法定の付与',
            GrantRepository::TYPE_OPENING   => '移行時の残日数',
            GrantRepository::TYPE_EXTRA     => '会社独自の追加付与',
            default                         => $type,
        };
    }

    /** 取得の区分の表示名。 */
    public static function usage_label(array $usage): string
    {
        return match ((string) ($usage['kind'] ?? '')) {
            LeaveUsage::FULL   => '全日',
            LeaveUsage::HALF   => '半日',
            LeaveUsage::HOURLY => '時間休（' . (int) ($usage['hours'] ?? 0) . '時間）',
            default            => '',
        };
    }

    /** 付与の日数の表示（「11日」「3日と5時間」「0.5日」。0日は付与しなかった記録なので「付与なし」）。 */
    public static function amount_label(float $days, int $hours): string
    {
        if ($days <= 0 && $hours <= 0) {
            return '付与なし';
        }
        $d = rtrim(rtrim(number_format($days, 1, '.', ''), '0'), '.');
        if ($hours > 0) {
            return ($days > 0 ? $d . '日と' : '') . $hours . '時間';
        }
        return $d . '日';
    }

    /** 年5日の表示（「1.5 / 5日」）。 */
    public static function days_label(float $days): string
    {
        return rtrim(rtrim(number_format($days, 1, '.', ''), '0'), '.');
    }
}
