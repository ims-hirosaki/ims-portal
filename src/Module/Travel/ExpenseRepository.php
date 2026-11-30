<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

if (!defined('ABSPATH')) {
    exit;
}

/** wp_travel_expenses の読み書き。SQLは必ず prepare を通し、user_id で絞る。物理削除はしない。 */
final class ExpenseRepository
{
    /**
     * 同一社員・同一日の通勤レコード（通常は1件。往路・復路に分けた日は往路→復路の2件。§3.3②・§7.1）。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function commutes_for_date(int $user_id, string $work_date): array
    {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . Schema::expenses_table() . " WHERE user_id = %d AND work_date = %s AND expense_type = 'commute' ORDER BY (commute_leg = 'inbound') ASC, id ASC",
                $user_id,
                $work_date
            ),
            ARRAY_A
        ) ?: [];
    }

    /**
     * 期間内の通勤レコード（勤務日順。同じ日は往路→復路の順）。往路・復路に分けた日は2件入る。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function commutes_in_range(int $user_id, string $start, string $end): array
    {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . Schema::expenses_table() . " WHERE user_id = %d AND expense_type = 'commute' AND work_date BETWEEN %s AND %s ORDER BY work_date ASC, (commute_leg = 'inbound') ASC, id ASC",
                $user_id,
                $start,
                $end
            ),
            ARRAY_A
        ) ?: [];
    }

    /**
     * 期間内で通勤費の同期対象になりうる日（出勤打刻のある日＋0円処理になる勤怠フラグの日＋通勤レコードが既にある日）。
     * 通勤レコードが既にある日を含めるのは、根拠が無くなった行を消すため。
     *
     * @return string[] 'Y-m-d' の昇順
     */
    public static function candidate_dates(int $user_id, string $start, string $end): array
    {
        global $wpdb;
        $logs  = \IMS\Module\Timecard\Schema::logs_table();
        $daily = \IMS\Module\Attendance\Schema::daily_attendance_table();
        $expenses = Schema::expenses_table();
        $dates = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT work_date FROM {$logs} WHERE user_id = %d AND punch_type = 'clock_in' AND voided_at IS NULL AND work_date BETWEEN %s AND %s
                 UNION
                 SELECT work_date FROM {$daily} WHERE user_id = %d AND attendance_flag IN ('paid_leave','legal_substitute','scheduled_substitute') AND work_date BETWEEN %s AND %s
                 UNION
                 SELECT work_date FROM {$expenses} WHERE user_id = %d AND expense_type = 'commute' AND work_date BETWEEN %s AND %s
                 ORDER BY work_date ASC",
                $user_id,
                $start,
                $end,
                $user_id,
                $start,
                $end,
                $user_id,
                $start,
                $end
            )
        ) ?: [];
        return array_map('strval', $dates);
    }

    /** @return array<string, mixed>|null 本人のレコード（他人のIDは見つからない扱い） */
    public static function find_by_id(int $id, int $user_id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . Schema::expenses_table() . ' WHERE id = %d AND user_id = %d', $id, $user_id),
            ARRAY_A
        );
        return $row ?: null;
    }

    /**
     * 期間内の事業別時間（勤務日 → 事業ID → 分）。事業のサジェスト用。
     *
     * @return array<string, array<int, int>>
     */
    public static function project_minutes_by_date(int $user_id, string $start, string $end): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT work_date, business_id, SUM(minutes) AS minutes FROM ' . \IMS\Module\Attendance\Schema::project_hours_table()
                . ' WHERE user_id = %d AND work_date BETWEEN %s AND %s GROUP BY work_date, business_id',
                $user_id,
                $start,
                $end
            ),
            ARRAY_A
        ) ?: [];
        $by = [];
        foreach ($rows as $r) {
            $by[(string) $r['work_date']][(int) $r['business_id']] = (int) $r['minutes'];
        }
        return $by;
    }

    /**
     * 期間内の車両借り上げ（勤務日・ID の昇順）。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function vehicles_in_range(int $user_id, string $start, string $end): array
    {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . Schema::expenses_table() . " WHERE user_id = %d AND expense_type = 'vehicle_rental' AND work_date BETWEEN %s AND %s ORDER BY work_date ASC, id ASC",
                $user_id,
                $start,
                $end
            ),
            ARRAY_A
        ) ?: [];
    }

    /** 本人の車両借り上げ1件を削除する（通勤レコードは対象外。確定済みの月度は呼び出し側で除く）。 */
    public static function delete_vehicle(int $id, int $user_id): bool
    {
        global $wpdb;
        return $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . Schema::expenses_table() . " WHERE id = %d AND user_id = %d AND expense_type = 'vehicle_rental'", $id, $user_id)
        ) === 1;
    }

    /**
     * 本人のその日の通勤レコードをすべて消す（車両借り上げは対象外）。提出済み以降の月度は呼び出し側で除く。
     * 通勤費の根拠（出勤打刻・有給など）が無くなった日の行を片付けるために使う。
     */
    public static function delete_commutes(int $user_id, string $work_date): bool
    {
        global $wpdb;
        return $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . Schema::expenses_table() . " WHERE user_id = %d AND work_date = %s AND expense_type = 'commute'", $user_id, $work_date)
        ) !== false;
    }

    /** 本人の通勤レコード1件を削除する（往路・復路の分割をやめるとき。車両借り上げは対象外）。 */
    public static function delete_commute_by_id(int $id, int $user_id): bool
    {
        global $wpdb;
        return $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . Schema::expenses_table() . " WHERE id = %d AND user_id = %d AND expense_type = 'commute'", $id, $user_id)
        ) === 1;
    }

    /** @param array<string, mixed> $row */
    public static function insert(array $row): bool
    {
        global $wpdb;
        return $wpdb->insert(Schema::expenses_table(), $row) !== false;
    }

    /** @param array<string, mixed> $data */
    public static function update(int $id, int $user_id, array $data): bool
    {
        global $wpdb;
        return $wpdb->update(Schema::expenses_table(), $data, ['id' => $id, 'user_id' => $user_id]) !== false;
    }
}
