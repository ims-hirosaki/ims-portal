<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 日次勤怠集計（wp_daily_attendance）の読み書き（03_attendance_management.md §5.3）。
 *
 * attendance_flag・hourly_leave_minutes を含めた最終値（AttendanceFlagCalculator が
 * 算出したもの）を保存する（3c）。「排他制御」は attendance_flag が単一のENUM列である
 * ことで自動的に満たされるため、ここでは単純に上書き保存するだけでよい。
 *
 * user_id + work_date の UNIQUE 制約があるため、既存行があれば UPDATE、なければ INSERT する
 * （$wpdb->replace は created_at が入れ直しになるため使わない）。
 */
final class DailyAttendanceRepository
{
    private static function table(): string
    {
        return Schema::daily_attendance_table();
    }

    /** @return array<string, mixed>|null */
    public static function find(int $user_id, string $work_date): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . self::table() . ' WHERE user_id = %d AND work_date = %s',
                $user_id,
                $work_date
            ),
            ARRAY_A
        );
        return $row ?: null;
    }

    /**
     * 指定期間に日次勤怠の行が1件でもあるか（読み取り専用。3m-2の未提出バッジで、
     * 勤務実績の無い月＝運用開始前・入社前の月を対象外にするために使う）。
     */
    public static function has_any_in_range(int $user_id, string $start, string $end): bool
    {
        global $wpdb;
        return (bool) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT 1 FROM ' . self::table() . ' WHERE user_id = %d AND work_date BETWEEN %s AND %s LIMIT 1',
                $user_id,
                $start,
                $end
            )
        );
    }

    /**
     * 指定期間の勤怠フラグ（読み取り専用。05 の有給申請で、対象日に別のフラグが付いていないかを見るために使う。5j-2）。
     * 行の無い日は含めない。
     *
     * @return array<string, string> 'Y-m-d' => attendance_flag
     */
    public static function flags_in_range(int $user_id, string $start, string $end): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT work_date, attendance_flag FROM ' . self::table() . ' WHERE user_id = %d AND work_date BETWEEN %s AND %s ORDER BY work_date',
                $user_id,
                $start,
                $end
            ),
            ARRAY_A
        );
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $out[(string) $r['work_date']] = (string) $r['attendance_flag'];
        }
        return $out;
    }

    /** 05 の決裁完了で書いてよい列（5k）。勤怠フラグ・労働時間は AttendanceFlagService / DailyAttendanceService だけが書く。 */
    private const APPROVAL_FIELDS = ['overtime_approved', 'overtime_approved_minutes', 'note'];

    /**
     * 05 の決裁完了の記録（残業の承認・遅刻早退のメモ）を書く（05 §4.1。5k）。その日の行が無ければ作る。
     * 労働時間などは触らない（打刻からの再計算は save() が行い、これらの列は保つ）。
     *
     * @param array<string, int|string|null> $fields APPROVAL_FIELDS の列だけ
     */
    public static function save_approval_fields(int $user_id, string $work_date, int $scheduled_minutes, array $fields): bool
    {
        $fields = array_intersect_key($fields, array_flip(self::APPROVAL_FIELDS));
        return $fields !== [] && self::save_fields($user_id, $work_date, $scheduled_minutes, $fields);
    }

    /**
     * 在宅の区分だけを書く（§3.6。5ac-1）。その日の行が無ければ作る。労働時間・勤怠フラグは触らない。
     */
    public static function save_remote_work(int $user_id, string $work_date, int $scheduled_minutes, string $remote_work): bool
    {
        return self::save_fields($user_id, $work_date, $scheduled_minutes, ['remote_work' => $remote_work]);
    }

    /** @param array<string, int|string|null> $fields */
    private static function save_fields(int $user_id, string $work_date, int $scheduled_minutes, array $fields): bool
    {
        global $wpdb;
        $existing_id = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . self::table() . ' WHERE user_id = %d AND work_date = %s',
            $user_id,
            $work_date
        ));
        if ($existing_id) {
            return $wpdb->update(self::table(), $fields, ['id' => (int) $existing_id]) !== false;
        }
        return $wpdb->insert(self::table(), $fields + [
            'user_id'           => $user_id,
            'work_date'         => $work_date,
            'scheduled_minutes' => $scheduled_minutes,
        ]) !== false;
    }

    /**
     * 勤怠フラグ適用後の最終値を保存する（AttendanceFlagCalculator::apply() の結果をそのまま渡す）。
     *
     * $rounded_clock_in_minutes / $rounded_clock_out_minutes は打刻ログの生の実時刻とは別に
     * 保存する丸め後の出退勤時刻（WorkTimeCalculator::calculate_day() 由来）。打刻が
     * 未完了・存在しない日（有給等）は null になる（要件定義書に無い追加仕様。ユーザー確認済み）。
     *
     * @param array{actual_minutes:?int, overtime_legal_min:?int, overtime_illegal_min:?int, late_night_minutes:?int} $metrics
     */
    public static function save(
        int $user_id,
        string $work_date,
        int $scheduled_minutes,
        string $attendance_flag,
        ?int $hourly_leave_minutes,
        array $metrics,
        ?int $rounded_clock_in_minutes = null,
        ?int $rounded_clock_out_minutes = null
    ): bool {
        global $wpdb;
        $table = self::table();

        $existing_id = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . $table . ' WHERE user_id = %d AND work_date = %s',
            $user_id,
            $work_date
        ));

        $data = [
            'attendance_flag'           => $attendance_flag,
            'hourly_leave_minutes'      => $hourly_leave_minutes,
            'scheduled_minutes'         => $scheduled_minutes,
            'rounded_clock_in_minutes'  => $rounded_clock_in_minutes,
            'rounded_clock_out_minutes' => $rounded_clock_out_minutes,
            'actual_minutes'            => $metrics['actual_minutes'],
            'overtime_legal_min'        => $metrics['overtime_legal_min'],
            'overtime_illegal_min'      => $metrics['overtime_illegal_min'],
            'late_night_minutes'        => $metrics['late_night_minutes'],
        ];

        if ($existing_id) {
            return $wpdb->update($table, $data, ['id' => (int) $existing_id]) !== false;
        }

        $data['user_id']   = $user_id;
        $data['work_date'] = $work_date;
        return $wpdb->insert($table, $data) !== false;
    }
}
