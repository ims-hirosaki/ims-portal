<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\AttendanceFlagCalculator;
use IMS\Module\Attendance\HolidayCalendar;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給休暇申請と勤怠の食い違いの判定（05 §4.1・03 §2.4。Phase 5j-2。2026-12-17 ユーザー確認済み）。
 *
 * DB/WPに触れない純粋関数だけを置く。データの取得と各画面・処理への接続は PaidLeaveGuard。
 * ・法定休日を含む申請は受け付けない（所定休日は有給を使える）。
 * ・勤怠を提出済み（以降）の月度にかかる申請は受け付けない。
 * ・承認待ち（審査中・差し戻し）の有給申請がある月度は、勤怠を提出させない。
 * ・対象日に別の勤怠フラグがある場合は、承認者に注意を出す（差し戻して勤怠を直してもらう）。
 */
final class PaidLeaveCheck
{
    /** 1件の申請で見る最大の日数（不正な長い期間で処理が重くならないように）。 */
    public const MAX_DAYS = 366;

    /**
     * 期間（両端を含む）の日付の一覧。不正・逆順・長すぎる期間は空配列。
     *
     * @return array<int, string>
     */
    public static function dates_between(string $from, string $to): array
    {
        $start = self::parse($from);
        $end   = self::parse($to);
        if ($start === null || $end === null || $start > $end) {
            return [];
        }
        $dates = [];
        for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
            $dates[] = $d->format('Y-m-d');
            if (count($dates) > self::MAX_DAYS) {
                return [];
            }
        }
        return $dates;
    }

    /** '2026-12-20' → '12月20日（日）'。 */
    public static function date_label(string $date): string
    {
        $d = self::parse($date);
        if ($d === null) {
            return $date;
        }
        return (int) $d->format('n') . '月' . (int) $d->format('j') . '日（' . HolidayCalendar::WEEKDAY_LABELS[(int) $d->format('w')] . '）';
    }

    /** '2026-12' → '2026年12月度'。 */
    public static function month_label(string $year_month): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', $year_month, $m)) {
            return $year_month;
        }
        return $m[1] . '年' . (int) $m[2] . '月度';
    }

    /** @param array<int, string> $legal_dates */
    public static function legal_holiday_message(array $legal_dates): ?string
    {
        if ($legal_dates === []) {
            return null;
        }
        return implode('、', array_map([self::class, 'date_label'], $legal_dates))
            . 'は法定休日のため、有給休暇を使えません。法定休日を除いて、期間を分けて申請してください。';
    }

    /** @param array<int, string> $locked_months 勤怠を提出済み（以降）の年月 'Y-m' */
    public static function locked_month_message(array $locked_months): ?string
    {
        if ($locked_months === []) {
            return null;
        }
        return implode('、', array_map([self::class, 'month_label'], $locked_months))
            . 'の勤怠はすでに提出されているため、この期間の有給休暇は申請できません。先に勤怠を差し戻してもらってください。';
    }

    /** 2つの期間（両端を含む 'Y-m-d'）が1日でも重なるか。 */
    public static function overlaps(string $a_start, string $a_end, string $b_start, string $b_end): bool
    {
        if (self::parse($a_start) === null || self::parse($a_end) === null) {
            return false;
        }
        return $a_start <= $b_end && $b_start <= $a_end;
    }

    /**
     * 勤怠の提出を止めるメッセージ。対象期間に重なる、承認待ちの有給申請があるとき。
     *
     * @param array<int, array{id:int|string, status:string, leave_start_date:?string, leave_end_date:?string}> $open_leaves
     */
    public static function pending_leave_message(array $open_leaves, string $period_start, string $period_end): ?string
    {
        $hits = [];
        foreach ($open_leaves as $leave) {
            $start = (string) ($leave['leave_start_date'] ?? '');
            $end   = (string) ($leave['leave_end_date'] ?? '') !== '' ? (string) $leave['leave_end_date'] : $start;
            if ($start !== '' && self::overlaps($start, $end, $period_start, $period_end)) {
                $state  = (string) $leave['status'] === ApprovalStateMachine::REJECTED ? '差し戻し中' : '審査中';
                $hits[] = '申請番号' . $leave['id'] . '（' . self::date_label($start) . ($end !== $start ? '〜' . self::date_label($end) : '') . '・' . $state . '）';
            }
        }
        if ($hits === []) {
            return null;
        }
        return 'この月度に、まだ決裁されていない有給休暇の申請があります：' . implode('、', $hits)
            . '。決裁が終わるか、申請を取り下げてから提出してください。';
    }

    /**
     * 対象日に付いている別の勤怠フラグ（フラグなし以外）。日付順。
     *
     * @param array<string, string> $flags_by_date 'Y-m-d' => attendance_flag
     * @return array<int, array{date:string, flag:string}>
     */
    public static function flag_conflicts(array $flags_by_date): array
    {
        ksort($flags_by_date);
        $out = [];
        foreach ($flags_by_date as $date => $flag) {
            $flag = (string) $flag;
            if ($flag !== '' && $flag !== AttendanceFlagCalculator::NONE) {
                $out[] = ['date' => (string) $date, 'flag' => $flag];
            }
        }
        return $out;
    }

    /** @param array<int, array{date:string, flag:string}> $conflicts */
    public static function flag_conflict_message(array $conflicts): ?string
    {
        if ($conflicts === []) {
            return null;
        }
        $items = array_map(
            static fn (array $c): string => self::date_label($c['date']) . ' ' . AttendanceFlagCalculator::label($c['flag']),
            $conflicts
        );
        return '対象日の勤怠に、すでに次の記録があります：' . implode('、', $items)
            . '。このままでは勤怠に反映できないため、差し戻して勤怠を確認してもらってください。';
    }

    private static function parse(string $date): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return ($d !== false && $d->format('Y-m-d') === $date) ? $d : null;
    }
}
