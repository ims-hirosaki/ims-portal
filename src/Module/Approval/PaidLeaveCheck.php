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
 * ・本人の審査中・差し戻し中・決裁済みの有給申請と、対象日が1日でも重なる申請は受け付けない（5ab-1・A26）。
 * ・対象日に別の勤怠フラグがある場合は、承認者に注意を出す（差し戻して勤怠を直してもらう）。
 */
final class PaidLeaveCheck
{
    /** 1件の申請で見る最大の日数（不正な長い期間で処理が重くならないように）。 */
    public const MAX_DAYS = 366;

    /** 承認待ちの詳細画面の注意の最後に添える案内（5j-3）。 */
    public const REVIEW_GUIDANCE = 'このままでは決裁しても勤怠に反映できません。差し戻して、申請者に確認してもらってください。';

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
     * 有給休暇の申請を受け付けないメッセージ。対象期間が、本人のほかの有給休暇申請と1日でも重なるとき（5ab-1・A26）。
     * 勤怠フラグは1日に1つなので、午前半休と午後半休・別の時間帯の時間休でも、同じ日なら重なりとして扱う（決裁時の扱いと同じ）。
     *
     * @param array<int, array{id:int|string, status:string, start_date:?string, end_date:?string}> $existing 審査中・差し戻し・決裁済みの申請（自分自身は除く）
     */
    public static function overlap_message(array $existing, string $start, string $end): ?string
    {
        $hits     = [];
        $guidance = [];
        foreach ($existing as $app) {
            $from = (string) ($app['start_date'] ?? '');
            $to   = (string) ($app['end_date'] ?? '') !== '' ? (string) $app['end_date'] : $from;
            if (!self::overlaps($from, $to, $start, $end)) {
                continue;
            }
            [$state, $advice] = match ((string) $app['status']) {
                ApprovalStateMachine::CONFIRMED => ['決裁済み', '決裁済みの申請を変えるときは、人事担当者に取り消しを依頼してください。'],
                ApprovalStateMachine::REJECTED  => ['差し戻し中', '差し戻し中の申請は、その申請を直して再提出するか、取り下げてください。'],
                default                         => ['審査中', '審査中の申請を変えるときは、その申請を取り下げてから申請し直してください。'],
            };
            $hits[] = '申請番号' . $app['id'] . '（' . self::date_label($from) . ($to !== $from ? '〜' . self::date_label($to) : '') . '・' . $state . '）';
            $guidance[$state] = $advice;
        }
        if ($hits === []) {
            return null;
        }
        return '同じ日の有給休暇申請がすでにあります：' . implode('、', $hits) . '。' . implode('', $guidance);
    }

    /**
     * 勤怠の提出を止めるメッセージ。対象期間に重なる、まだ決裁されていない申請（有給・残業・遅刻早退）があるとき（5j-2・5k）。
     *
     * @param array<int, array{id:int|string, status:string, type_name:string, start_date:?string, end_date:?string}> $open
     */
    public static function pending_application_message(array $open, string $period_start, string $period_end): ?string
    {
        $hits = [];
        foreach ($open as $app) {
            $start = (string) ($app['start_date'] ?? '');
            $end   = (string) ($app['end_date'] ?? '') !== '' ? (string) $app['end_date'] : $start;
            if ($start !== '' && self::overlaps($start, $end, $period_start, $period_end)) {
                $state  = (string) $app['status'] === ApprovalStateMachine::REJECTED ? '差し戻し中' : '審査中';
                $hits[] = '申請番号' . $app['id'] . '（' . $app['type_name'] . '・' . self::date_label($start) . ($end !== $start ? '〜' . self::date_label($end) : '') . '・' . $state . '）';
            }
        }
        if ($hits === []) {
            return null;
        }
        return 'この月度に、まだ決裁されていない申請があります：' . implode('、', $hits)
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
        return '対象日の勤怠に、すでに次の記録があります：' . implode('、', $items) . '。';
    }

    /**
     * 決裁済みの有給休暇申請の日 => 月次勤務表でフラグを変えられない理由（03 §3.2・5w）。
     * 期間（$start〜$end）の外の日は含めない。
     *
     * @param array<int, array{id:int|string, start_date:?string, end_date:?string}> $confirmed
     * @return array<string, string>
     */
    public static function flag_locks(array $confirmed, string $start, string $end): array
    {
        $locks = [];
        foreach ($confirmed as $app) {
            $from = (string) ($app['start_date'] ?? '');
            $to   = (string) ($app['end_date'] ?? '') !== '' ? (string) $app['end_date'] : $from;
            foreach (self::dates_between($from, $to) as $date) {
                if ($date >= $start && $date <= $end && !isset($locks[$date])) {
                    $locks[$date] = '申請番号' . $app['id'] . 'で決裁された有給休暇の日のため、ここでは変えられません。'
                        . '取り消すときは、人事担当者に申請の取り消しを依頼してください。';
                }
            }
        }
        ksort($locks);
        return $locks;
    }

    /**
     * 勤怠フラグ → 有給休暇申請の区分（月次勤務表から申請画面を開くとき。5w）。知らないフラグは null。
     */
    public static function leave_type_for_flag(string $flag): ?string
    {
        return [
            AttendanceFlagCalculator::PAID_LEAVE   => 'full',
            AttendanceFlagCalculator::HALF_DAY_AM  => 'half_am',
            AttendanceFlagCalculator::HALF_DAY_PM  => 'half_pm',
            AttendanceFlagCalculator::HOURLY_LEAVE => 'hourly',
        ][$flag] ?? null;
    }

    /**
     * 月次勤務表から開いたときの有給休暇申請の初期値（5w）。
     * 区分か日付が正しくなければ空配列（何も入れずに開く）。
     *
     * @return array<string, string>
     */
    public static function prefill_values(string $leave_type, string $date): array
    {
        if (!in_array($leave_type, ['full', 'half_am', 'half_pm', 'hourly'], true)) {
            return [];
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            return [];
        }
        return ['leave_type' => $leave_type, 'leave_start_date' => $date, 'leave_end_date' => $date];
    }

    /**
     * 有給の区分 → 勤怠フラグ（5j-3）。知らない区分は null。
     */
    public static function target_flag(string $leave_type): ?string
    {
        return [
            'full'    => AttendanceFlagCalculator::PAID_LEAVE,
            'half_am' => AttendanceFlagCalculator::HALF_DAY_AM,
            'half_pm' => AttendanceFlagCalculator::HALF_DAY_PM,
            'hourly'  => AttendanceFlagCalculator::HOURLY_LEAVE,
        ][$leave_type] ?? null;
    }

    /** 時間休の時間数（'1.5' 等）→ 分。時間休以外・0以下・不正は null。 */
    public static function hourly_minutes(string $leave_type, string $leave_hours): ?int
    {
        if ($leave_type !== 'hourly' || !is_numeric($leave_hours)) {
            return null;
        }
        $minutes = (int) round((float) $leave_hours * 60);
        return $minutes > 0 ? $minutes : null;
    }

    /**
     * 有給休暇の申請 → 09 の取得の形（date・kind full|half|hourly・hours）。09 の残日数・時間休の上限と突き合わせるのに使う（5z-9）。
     * 時間休の時間数は、勤怠に入れたときと同じく1時間未満を切り上げる（09 の LeaveUsage と同じ数え方）。読み取れなければ空配列。
     *
     * @return array<int, array{date:string, kind:string, hours:int}>
     */
    public static function request_usages(string $leave_type, string $start, string $end, string $leave_hours): array
    {
        $kind = [
            'full'    => \IMS\Module\PaidLeave\LeaveUsage::FULL,
            'half_am' => \IMS\Module\PaidLeave\LeaveUsage::HALF,
            'half_pm' => \IMS\Module\PaidLeave\LeaveUsage::HALF,
            'hourly'  => \IMS\Module\PaidLeave\LeaveUsage::HOURLY,
        ][$leave_type] ?? null;
        $minutes = self::hourly_minutes($leave_type, $leave_hours);
        if ($kind === null || ($leave_type === 'hourly' && $minutes === null)) {
            return [];
        }
        $hours = $minutes === null ? 0 : (int) ceil($minutes / 60);
        $out   = [];
        foreach (self::dates_between($start, $end !== '' ? $end : $start) as $date) {
            $out[] = ['date' => $date, 'kind' => $kind, 'hours' => $hours];
        }
        return $out;
    }

    /**
     * 決裁完了を止めるときのメッセージ（承認者向け）。止める理由が無ければ null。
     *
     * @param array<int, string> $reasons legal_holiday_message() などの結果（null は除いて渡す）
     */
    public static function confirm_block_message(array $reasons): ?string
    {
        if ($reasons === []) {
            return null;
        }
        return 'この申請は勤怠に反映できないため、決裁できません。' . implode(' ', $reasons)
            . ' 差し戻して、申請者に確認してもらってください。';
    }

    /**
     * 決裁を取り消したときに勤怠を元に戻すための記録（'_rollback_snapshot'。05 §4.1・§4.2。5l で使う）。
     *
     * @param array<string, array<string, mixed>|null> $previous_by_date 'Y-m-d' => 書き換える前の wp_daily_attendance の行（無ければ null）
     */
    public static function rollback_snapshot(string $applied_flag, ?int $applied_minutes, array $previous_by_date): string
    {
        ksort($previous_by_date);
        $days = [];
        foreach ($previous_by_date as $date => $row) {
            $days[] = [
                'date'                 => (string) $date,
                'existed'              => $row !== null,
                'flag'                 => $row !== null ? (string) $row['attendance_flag'] : AttendanceFlagCalculator::NONE,
                'hourly_leave_minutes' => ($row !== null && $row['hourly_leave_minutes'] !== null) ? (int) $row['hourly_leave_minutes'] : null,
            ];
        }
        return (string) json_encode([
            'version'              => 1,
            'type'                 => ApprovalTypeCatalog::PAID_LEAVE,
            'applied_flag'         => $applied_flag,
            'applied_minutes'      => $applied_minutes,
            'days'                 => $days,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 管理者取消（5l-2）で有給の書き換えを元に戻す計画。決裁のあとで勤怠が書き換えられた日があれば conflicts に入れる
     * （そのまま戻すと手で直した内容が消えるため、取消を止める）。
     *
     * @param array<string, mixed>                     $snapshot '_rollback_snapshot' を json_decode したもの
     * @param array<string, array<string, mixed>|null> $current  'Y-m-d' => 今の wp_daily_attendance の行（無ければ null）
     * @return array{restore:array<int, array{date:string, flag:string, minutes:?int}>, conflicts:array<int, string>}
     */
    public static function rollback_plan(array $snapshot, array $current): array
    {
        $applied = (string) ($snapshot['applied_flag'] ?? '');
        $minutes = isset($snapshot['applied_minutes']) ? (int) $snapshot['applied_minutes'] : null;
        $restore = [];
        $conflicts = [];
        foreach ((array) ($snapshot['days'] ?? []) as $day) {
            $date = (string) ($day['date'] ?? '');
            $now  = $current[$date] ?? null;
            $now_flag    = $now !== null ? (string) $now['attendance_flag'] : AttendanceFlagCalculator::NONE;
            $now_minutes = ($now !== null && $now['hourly_leave_minutes'] !== null) ? (int) $now['hourly_leave_minutes'] : null;
            if ($now_flag !== $applied || ($applied === AttendanceFlagCalculator::HOURLY_LEAVE && $now_minutes !== $minutes)) {
                $conflicts[] = self::date_label($date) . ' 今は「' . AttendanceFlagCalculator::label($now_flag) . ($now_minutes !== null ? '・' . $now_minutes . '分' : '') . '」';
                continue;
            }
            $restore[] = [
                'date'    => $date,
                'flag'    => (string) ($day['flag'] ?? AttendanceFlagCalculator::NONE),
                'minutes' => isset($day['hourly_leave_minutes']) ? (int) $day['hourly_leave_minutes'] : null,
            ];
        }
        return ['restore' => $restore, 'conflicts' => $conflicts];
    }

    /** @param array<int, string> $conflicts rollback_plan() の conflicts */
    public static function changed_after_message(array $conflicts): ?string
    {
        if ($conflicts === []) {
            return null;
        }
        return '決裁のあとで勤怠が書き換えられている日があります：' . implode('、', $conflicts) . '。勤怠を確認してから取り消してください。';
    }

    /** @param array<int, string> $locked_months */
    public static function cancel_locked_message(array $locked_months): ?string
    {
        if ($locked_months === []) {
            return null;
        }
        return implode('、', array_map([self::class, 'month_label'], $locked_months))
            . 'の勤怠はすでに提出されているため、勤怠を元に戻せません。先に勤怠を差し戻してから取り消してください。';
    }

    /** @param array<int, string> $reasons */
    public static function cancel_block_message(array $reasons): ?string
    {
        return $reasons === [] ? null : 'この申請は取り消せません。' . implode(' ', $reasons);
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
