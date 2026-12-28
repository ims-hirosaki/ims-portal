<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\BusinessRepository;
use IMS\Module\Attendance\DailyAttendanceRepository;
use IMS\Module\Attendance\MonthlySummaryService;
use IMS\Module\Attendance\RemoteWorkCalculator;
use IMS\Module\Attendance\SalaryCycleSettings;
use IMS\Module\Timecard\Repository as TimecardRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 通勤交通費の自動生成（04 §3.1）。
 *
 * その日の出勤打刻（02）と勤怠フラグ（03）から、通勤レコードを作る／0円処理にする。
 * 何度呼んでも結果は同じ（べき等）。スタッフが編集した内容は上書きしない。
 * 出勤打刻も有給・振替休も無くなった日の通勤レコードは削除する（4q。提出前の月度のみ）。
 * 提出済み以降の月度（読み取り専用）には何もしない（§3.5。差し戻し後に再び編集できる状態で呼ばれたとき反映される）。
 * 事業（business_id）は NULL で作る。サジェストは画面側で行う。
 */
final class CommuteService
{
    public const RESULT_CREATED   = 'created';
    public const RESULT_UPDATED   = 'updated';
    public const RESULT_DELETED   = 'deleted';
    public const RESULT_UNCHANGED = 'unchanged';
    public const RESULT_LOCKED    = 'locked';
    public const RESULT_FAILED    = 'failed';

    /** 02・03のフックから呼ぶ入口。打刻や勤怠フラグ更新の本処理を妨げないよう、例外は握りつぶす。 */
    public static function on_day_changed(int $user_id, string $work_date): void
    {
        try {
            self::sync_day($user_id, $work_date);
        } catch (\Throwable $e) {
            // ベストエフォート：交通費側の失敗で打刻・勤怠の処理を止めない。
        }
    }

    /** 02 の打刻イベント（ims_timecard_punched）用。出勤打刻のときだけ動く。 */
    public static function on_punched(int $user_id, string $punch_type, string $work_date): void
    {
        if ($punch_type === 'clock_in') {
            self::on_day_changed($user_id, $work_date);
        }
    }

    /**
     * 期間分をまとめて同期する（運用開始前の打刻や、取りこぼしの補完用。画面を開いたときに呼ぶ）。
     * 提出済み以降の月度は sync_day が何もしない。
     */
    public static function sync_period(int $user_id, string $start, string $end): void
    {
        foreach (ExpenseRepository::candidate_dates($user_id, $start, $end) as $date) {
            self::on_day_changed($user_id, $date);
        }
    }

    /** 1日分を同期する。同じ社員・同じ日の処理が重なっても2件作らないよう、1つずつ行う（5ab-2）。 */
    public static function sync_day(int $user_id, string $work_date): string
    {
        return CommuteDayLock::run($user_id, $work_date, static fn (): string => self::sync_day_locked($user_id, $work_date), self::RESULT_FAILED);
    }

    private static function sync_day_locked(int $user_id, string $work_date): string
    {
        $year_month = SalaryCycleSettings::year_month_for_date($work_date);
        if (!MonthlySummaryService::is_editable($user_id, $year_month)) {
            return self::RESULT_LOCKED;
        }

        $daily        = DailyAttendanceRepository::find($user_id, $work_date);
        $flag         = $daily !== null ? (string) $daily['attendance_flag'] : 'none';
        $has_clock_in = false;
        foreach (TimecardRepository::logs_for_date($user_id, $work_date) as $log) {
            if ($log['punch_type'] === 'clock_in') {
                $has_clock_in = true;
                break;
            }
        }

        $without_office = RemoteWorkCalculator::is_without_office($flag, (string) ($daily['remote_work'] ?? RemoteWorkCalculator::NONE));
        $decision       = CommutePlanner::decide($flag, $has_clock_in, $without_office);
        // 有給用の既定の事業を入れるのは、有給・振替休で0円にする日だけ。在宅の日は働いた事業が事業別時間から入る。
        $zero_business_id = $without_office ? null : self::zero_business_id();
        $mode     = CalcSettings::rounding_mode();
        $existing = ExpenseRepository::commutes_for_date($user_id, $work_date);

        if ($existing !== []) {
            if (CommutePlanner::should_delete($decision)) {
                return ExpenseRepository::delete_commutes($user_id, $work_date) ? self::RESULT_DELETED : self::RESULT_FAILED;
            }
            // 往路・復路に分けた日は2件。それぞれを判定に合わせて直す。
            $result = self::RESULT_UNCHANGED;
            foreach ($existing as $rec) {
                $update = CommutePlanner::reconcile($rec, $decision, $mode, $zero_business_id);
                if ($update === null) {
                    continue;
                }
                if (!ExpenseRepository::update((int) $rec['id'], $user_id, $update)) {
                    return self::RESULT_FAILED;
                }
                $result = self::RESULT_UPDATED;
                if (($update['amount'] ?? null) === 0 && (int) $rec['amount'] > 0) {
                    // 金額の入っていた通勤を0円にした（有給・振替休・在宅）。05 がスタッフへのお知らせに使う（04 §3.1。5o-3）。
                    do_action('ims_travel_commute_zeroed', $user_id, $work_date, (int) $rec['amount']);
                }
            }
            return $result;
        }

        $price = TravelConditionService::unit_price($user_id, $work_date); // その日に効いている単価（4aa・A12）
        $row   = CommutePlanner::new_record($user_id, $work_date, $decision, TravelConditionService::one_way_km($user_id, $work_date), $price, $mode, $zero_business_id);
        if ($row === null) {
            return self::RESULT_UNCHANGED;
        }
        return ExpenseRepository::insert($row) ? self::RESULT_CREATED : self::RESULT_FAILED;
    }

    /**
     * 0円処理の日（有給・振替休）に自動で入れる事業 ＝ 03 の「有給日のデフォルト事業」（事業マスタ）。
     * 未設定・無効な事業なら null（未設定のまま。0円なので提出はブロックしない）。
     */
    private static function zero_business_id(): ?int
    {
        $default = BusinessRepository::default_for_paid_leave();
        if ($default === null) {
            return null;
        }
        $id = (int) $default['business_id'];
        return isset(CommuteEditService::active_business_ids()[$id]) ? $id : null;
    }
}
