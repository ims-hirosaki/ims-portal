<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 月次締め・提出・承認のステータス定義と、提出時の集計値算出を行う純粋ロジック
 * （03_attendance_management.md §3.4・§3.5）。
 *
 * このクラスはDB/WordPressに触れない。集計対象の日別データは
 * AttendanceGridService::month_data() の 'days' をそのまま渡す想定。
 */
final class MonthlySummaryCalculator
{
    public const DRAFT               = 'draft';
    public const SUBMITTED           = 'submitted';
    public const CHECKED             = 'checked';
    public const REJECTED_BY_CHECKER = 'rejected_by_checker';
    public const REJECTED_BY_ADMIN   = 'rejected_by_admin';
    public const CONFIRMED           = 'confirmed';

    public const STATUSES = [
        self::DRAFT,
        self::SUBMITTED,
        self::CHECKED,
        self::REJECTED_BY_CHECKER,
        self::REJECTED_BY_ADMIN,
        self::CONFIRMED,
    ];

    /** 提出（新規・再提出とも）を受け付けられる元ステータス（§3.4 状態遷移図）。 */
    public const SUBMITTABLE_FROM = [self::DRAFT, self::REJECTED_BY_CHECKER, self::REJECTED_BY_ADMIN];

    /** 出勤日数にカウントする勤怠フラグ（§4.2 弥生CSV「出勤日数」定義に準拠）。 */
    private const WORK_DAY_FLAGS = [
        AttendanceFlagCalculator::NONE,
        AttendanceFlagCalculator::HOLIDAY_WORK,
        AttendanceFlagCalculator::HOURLY_LEAVE,
        AttendanceFlagCalculator::HALF_DAY_AM,
        AttendanceFlagCalculator::HALF_DAY_PM,
    ];

    /**
     * 1か月分の日別データ（AttendanceGridService::month_data()['days']）から、
     * wp_monthly_summary の total_* に保存する集計値を算出する。
     *
     * 週次の法定外残業（週40時間超）は WeeklyOvertimeCalculator で算出し、
     * total_overtime_illegal に加算する。週40時間を超えた分のうち日次で法定内残業として
     * 数えていた分は total_overtime_legal から差し引く（二重計上の解消。§3.1・§7.1）。
     * 対象期間をまたぐ週は対象期間内の日だけを数える（§7.1）ため、$days だけで完結する。
     *
     * @param array<string, array<string, mixed>> $days
     * @return array{
     *   total_work_days:int, total_actual_minutes:int, total_overtime_legal:int,
     *   total_overtime_illegal:int, total_late_night_min:int, total_paid_leave_days:float
     * }
     */
    public static function aggregate(array $days): array
    {
        $total_work_days       = 0;
        $total_actual_minutes  = 0;
        $total_overtime_legal  = 0;
        $total_overtime_illegal = 0;
        $total_late_night      = 0;
        $total_paid_leave_days = 0.0;

        foreach ($days as $day) {
            $flag = (string) ($day['attendance_flag'] ?? AttendanceFlagCalculator::NONE);

            if (self::is_work_day($flag, $day)) {
                $total_work_days++;
            }
            if ($flag === AttendanceFlagCalculator::PAID_LEAVE) {
                $total_paid_leave_days += 1.0;
            } elseif (in_array($flag, [AttendanceFlagCalculator::HALF_DAY_AM, AttendanceFlagCalculator::HALF_DAY_PM], true)) {
                $total_paid_leave_days += 0.5;
            }

            $total_actual_minutes   += (int) ($day['actual_minutes'] ?? 0);
            $total_overtime_legal   += (int) ($day['overtime_legal_min'] ?? 0);
            $total_overtime_illegal += (int) ($day['overtime_illegal_min'] ?? 0);
            $total_late_night       += (int) ($day['late_night_minutes'] ?? 0);
        }

        $weekly = WeeklyOvertimeCalculator::calculate($days);
        $total_overtime_illegal += $weekly['weekly_illegal_min'];
        $total_overtime_legal    = max(0, $total_overtime_legal - $weekly['legal_reduction_min']);

        return [
            'total_work_days'        => $total_work_days,
            'total_actual_minutes'   => $total_actual_minutes,
            'total_overtime_legal'   => $total_overtime_legal,
            'total_overtime_illegal' => $total_overtime_illegal,
            'total_late_night_min'   => $total_late_night,
            'total_paid_leave_days'  => $total_paid_leave_days,
        ];
    }

    /**
     * 出勤日数に数える日か（§4.2 弥生CSV「出勤日数」＝フラグなし出勤＋休日出勤＋時間休＋半日休）。
     * フラグなしの日は、出勤打刻（clock_in）がある日だけを数える。打刻もフラグも無い日は
     * 欠勤または休日であり出勤ではない（§3.2「フラグなし・打刻なしの日の扱い」）。
     * 3f時点では打刻の有無を見ておらず、土日・欠勤日まで出勤に数えていた不具合を修正した。
     */
    public static function is_work_day(string $flag, array $day): bool
    {
        if (!in_array($flag, self::WORK_DAY_FLAGS, true)) {
            return false;
        }
        if ($flag === AttendanceFlagCalculator::NONE) {
            return ($day['clock_in_minutes'] ?? null) !== null;
        }
        return true;
    }

    /** 'Y-m' 形式で、月が 01〜12 かどうか（DB/WPに触れない純粋関数）。「2026-13」「2026-00」は通さない（修正管理表 A37）。 */
    public static function is_valid_year_month(string $year_month): bool
    {
        return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $year_month);
    }

    /**
     * 画面に出す差し戻し理由。差し戻し中（rejected_by_checker / rejected_by_admin）のときだけ返し、それ以外は null（4al）。
     * 再提出・承認・確定のあとも DB の rejection_comment は記録として残るが、画面には出さない（03 §4.1「差し戻し中は差し戻しコメントを表示」）。
     */
    public static function visible_rejection_comment(string $status, ?string $comment): ?string
    {
        if (!in_array($status, [self::REJECTED_BY_CHECKER, self::REJECTED_BY_ADMIN], true)) {
            return null;
        }
        $comment = $comment !== null ? trim($comment) : '';
        return $comment !== '' ? $comment : null;
    }

    /** 画面表示用のステータス名（非技術者向けの平易な日本語。3f-4）。 */
    public static function label(string $status): string
    {
        return match ($status) {
            self::DRAFT               => '未提出',
            self::SUBMITTED           => '提出済み（確認待ち）',
            self::CHECKED             => 'チェック済み（最終承認待ち）',
            self::REJECTED_BY_CHECKER => '差し戻されました（チェック担当者より）',
            self::REJECTED_BY_ADMIN   => '差し戻されました（最終承認者より）',
            self::CONFIRMED           => '確定済み',
            default                   => $status,
        };
    }
}
