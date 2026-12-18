<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 事業別時間の自動割り当て（03 §3.3「有給日の自動割り当て」「通常勤務日のデフォルト事業自動割り当て」）の
 * 行を組み立てる純粋ロジック。DB/WordPressに触れない。
 *
 * 返す行は ProjectHourRepository::replace_day() にそのまま渡せる形
 * （['business_id', 'start_minutes', 'end_minutes', 'is_auto_assigned' => true]）。
 */
final class AutoAllocationCalculator
{
    /**
     * 有給日の割り当て：所定の始業時刻から所定労働時間分を、休憩を挟まない1つの時間帯で割り当てる。
     * 割当先の事業が無い・所定労働時間が0以下なら空配列。
     *
     * @return array<int, array{business_id:int, start_minutes:int, end_minutes:int, is_auto_assigned:bool}>
     */
    public static function paid_leave_rows(?int $business_id, int $start_minutes, int $scheduled_minutes): array
    {
        if ($business_id === null || $business_id <= 0 || $scheduled_minutes <= 0) {
            return [];
        }
        return [[
            'business_id'      => $business_id,
            'start_minutes'    => $start_minutes,
            'end_minutes'      => $start_minutes + $scheduled_minutes,
            'is_auto_assigned' => true,
        ]];
    }

    /**
     * 通常勤務日の割り当て：出勤〜退勤（丸め後）から休憩時間帯を除いた区間を、すべてデフォルト事業に割り当てる。
     * 休憩が複数回あれば複数行に分割する。0分の区間は作らない。
     *
     * @param array<int, array{0:int, 1:int}> $breaks 休憩区間（丸め後。WorkTimeCalculator の rounded_breaks）
     * @return array<int, array{business_id:int, start_minutes:int, end_minutes:int, is_auto_assigned:bool}>
     */
    public static function default_business_rows(?int $business_id, int $clock_in_minutes, int $clock_out_minutes, array $breaks): array
    {
        if ($business_id === null || $business_id <= 0 || $clock_out_minutes <= $clock_in_minutes) {
            return [];
        }

        $sorted = $breaks;
        usort($sorted, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $rows   = [];
        $cursor = $clock_in_minutes;
        foreach ($sorted as [$break_start, $break_end]) {
            $break_start = max($break_start, $clock_in_minutes);
            $break_end   = min($break_end, $clock_out_minutes);
            if ($break_end <= $break_start) {
                continue;
            }
            if ($break_start > $cursor) {
                $rows[] = self::row($business_id, $cursor, $break_start);
            }
            $cursor = max($cursor, $break_end);
        }
        if ($clock_out_minutes > $cursor) {
            $rows[] = self::row($business_id, $cursor, $clock_out_minutes);
        }
        return $rows;
    }

    /**
     * 既存の割り当てを自動割り当てで置き換えてよいか。割り当てが無い、または自動割り当ての行だけのとき true
     * （スタッフが手で入力・修正した行がある日は上書きしない）。
     *
     * @param array<int, array<string, mixed>> $existing ProjectHourRepository::for_date() の行
     */
    public static function can_replace(array $existing): bool
    {
        foreach ($existing as $row) {
            if ((int) ($row['is_auto_assigned'] ?? 0) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * 有給を外したときに、自動割り当ての行を取り除くか。自動割り当ての行だけが残っているとき true。
     *
     * @param array<int, array<string, mixed>> $existing
     */
    public static function should_clear_on_flag_off(array $existing): bool
    {
        return $existing !== [] && self::can_replace($existing);
    }

    /** resync_default_business() の判定結果 */
    public const KEEP    = 'keep';    // 何もしない
    public const REPLACE = 'replace'; // rows で置き換える
    public const CLEAR   = 'clear';   // 自動割り当ての行を取り除く

    /**
     * 通常勤務日の自動割り当てを、その日の最新の打刻で判定し直す（03 §3.3。2026-12-18 変更：打刻が変わるたびに判定）。
     *
     * ・手で入力・修正した行がある日、事業別時間の入力が要らない日（有給・振替休）は触らない。
     * ・割り当てる事業は、すでに自動割り当ての行があればその事業を引き継ぎ、無ければ $default_business_id。
     * ・正常な打刻の日（$raw が null でなく実労働が0分より多い）なら行を作り直す。内容が同じなら KEEP。
     * ・正常でない日（打刻の途中・退勤を取り消した等）は、自動割り当ての行が残っていれば取り除く。
     *
     * @param array<int, array{business_id:int, start_minutes:int, end_minutes:int, is_auto_assigned:bool|int}> $existing
     *        その日の割り当て（start/end は work_date 0時からの分に変換済み）
     * @param bool $needs_work_allocation 勤怠フラグが、打刻に基づく事業別時間の入力を要する日なら true
     *        （有給・振替休は false）
     * @param array{actual_minutes:int, rounded_clock_in_minutes:int, rounded_clock_out_minutes:int, rounded_breaks?:array<int, array{0:int, 1:int}>}|null $raw
     *        WorkTimeCalculator::calculate_day() の結果（正常でない日は null）
     * @return array{action:string, rows:array<int, array{business_id:int, start_minutes:int, end_minutes:int, is_auto_assigned:bool}>}
     */
    public static function resync_default_business(array $existing, bool $needs_work_allocation, ?array $raw, ?int $default_business_id): array
    {
        $keep = ['action' => self::KEEP, 'rows' => []];
        if (!$needs_work_allocation || !self::can_replace($existing)) {
            return $keep;
        }

        $business_id = $existing !== [] ? (int) $existing[0]['business_id'] : $default_business_id;

        $rows = [];
        if ($raw !== null && (int) $raw['actual_minutes'] > 0) {
            $rows = self::default_business_rows(
                $business_id,
                (int) $raw['rounded_clock_in_minutes'],
                (int) $raw['rounded_clock_out_minutes'],
                $raw['rounded_breaks'] ?? []
            );
        }

        if ($rows === []) {
            return $existing === [] ? $keep : ['action' => self::CLEAR, 'rows' => []];
        }
        if (self::same_rows($existing, $rows)) {
            return $keep;
        }
        return ['action' => self::REPLACE, 'rows' => $rows];
    }

    /**
     * @param array<int, array<string, mixed>> $a
     * @param array<int, array<string, mixed>> $b
     */
    private static function same_rows(array $a, array $b): bool
    {
        $key = static fn(array $rows): array => array_map(
            static fn(array $r): string => (int) $r['business_id'] . ':' . (int) $r['start_minutes'] . '-' . (int) $r['end_minutes'],
            $rows
        );
        $ka = $key($a);
        $kb = $key($b);
        sort($ka);
        sort($kb);
        return $ka === $kb;
    }

    /** @return array{business_id:int, start_minutes:int, end_minutes:int, is_auto_assigned:bool} */
    private static function row(int $business_id, int $start, int $end): array
    {
        return ['business_id' => $business_id, 'start_minutes' => $start, 'end_minutes' => $end, 'is_auto_assigned' => true];
    }
}
