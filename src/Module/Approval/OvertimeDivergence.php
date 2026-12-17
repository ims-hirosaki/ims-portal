<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Timecard\Schema as TimecardSchema;
use IMS\Module\Timecard\Settings as TimecardSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 残業申請と実際の退勤打刻のずれを、画面に出すために集める（05 §5.2.1・§5.2.2・§5.3）。判定は OvertimeDivergenceCalculator。
 *
 * ・退勤打刻は 02 の wp_attendance_logs（取り消していないもの）を読むだけ。書き込まない。
 * ・しきい値は 02 の打刻設定「ずれが何分以上でアラートを送るか」（02 §2.1③）を使う。
 *   05 §5.5 は稟議の通知設定にもしきい値を置くと書いているが、同じ値が2か所にあると食い違うため、1か所（打刻設定）にまとめた。
 * ・その場で打刻を読むので、あとから打刻を直したときも画面の表示はいまの打刻に合う。
 */
final class OvertimeDivergence
{
    public static function threshold(): int
    {
        $min = class_exists(TimecardSettings::class) ? TimecardSettings::alert_threshold_min() : OvertimeDivergenceCalculator::DEFAULT_THRESHOLD;
        return OvertimeDivergenceCalculator::normalize_threshold($min);
    }

    /**
     * 残業申請ごとのずれ。残業以外・入力が読めない申請は含めない。
     *
     * @param array<int, array<string, mixed>> $rows    id・user_id・type_code を持つ行
     * @param array<int, array{input:array<string,mixed>}> $details ApprovalRepository::details_for()
     * @return array<int, array{date:string, planned_end:string, clock_out:?string, diff:?int, divergent:bool}>
     */
    public static function for_rows(array $rows, array $details): array
    {
        $targets = [];
        foreach ($rows as $r) {
            if ((string) ($r['type_code'] ?? '') !== ApprovalTypeCatalog::OVERTIME) {
                continue;
            }
            $id    = (int) $r['id'];
            $input = $details[$id]['input'] ?? [];
            $date  = (string) ($input['target_date'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $targets[$id] = [(int) $r['user_id'], $date, $input];
            }
        }
        if ($targets === []) {
            return [];
        }
        $clock_outs = self::clock_outs(array_map(static fn(array $t): array => [$t[0], $t[1]], $targets));
        $threshold  = self::threshold();
        $out = [];
        foreach ($targets as $id => [$uid, $date, $input]) {
            $c = OvertimeDivergenceCalculator::compare($input, $clock_outs[$uid . '|' . $date] ?? null, $threshold);
            if ($c !== null) {
                $out[$id] = $c;
            }
        }
        return $out;
    }

    /**
     * 人と勤務日ごとの、最後の退勤打刻。
     *
     * @param array<int, array{0:int, 1:string}> $pairs [user_id, work_date]
     * @return array<string, string> 'user_id|Y-m-d' => 'Y-m-d H:i:s'
     */
    public static function clock_outs(array $pairs): array
    {
        global $wpdb;
        $where = [];
        $args  = [];
        foreach ($pairs as [$uid, $date]) {
            $key = $uid . '|' . $date;
            if (isset($where[$key])) {
                continue;
            }
            $where[$key] = '(user_id = %d AND work_date = %s)';
            $args[] = (int) $uid;
            $args[] = (string) $date;
        }
        if ($where === []) {
            return [];
        }
        $table = TimecardSchema::logs_table();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, work_date, MAX(punched_at) AS punched_at FROM {$table}
                 WHERE punch_type = 'clock_out' AND voided_at IS NULL AND (" . implode(' OR ', $where) . ')
                 GROUP BY user_id, work_date',
                ...$args
            ),
            ARRAY_A
        );
        $out = [];
        foreach ((array) $rows as $r) {
            $out[(int) $r['user_id'] . '|' . (string) $r['work_date']] = (string) $r['punched_at'];
        }
        return $out;
    }
}
