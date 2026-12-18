<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Module\Timecard\Repository as TimecardRepository;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 事業別時間の自動割り当てを保存するサービス（03 §3.3）。
 * どの行を作るか・上書きしてよいかの判定は AutoAllocationCalculator（純粋関数）に任せる。
 *
 * ・3q-2 有給日：勤怠フラグを有給にしたとき、全社共通の所定の始業時刻（WorkStartSettings）から
 *   所定労働時間分を、有給のデフォルト事業（is_default_for_paid_leave）へ割り当てる。
 *   有給を外したときは、自動割り当てのまま手を加えていない行を取り除く。
 *
 * ・3q-4 通常勤務日：社員のデフォルト事業（default_business_id）へ、出勤〜退勤（丸め後）から休憩を除いた時間を
 *   割り当てる。手で入力済みの日・有給や振替休の日・提出後（編集ロック中）の月は行わない。
 *   5t-1 で、退勤打刻だけでなく打刻の修正・追加・取り消し（テスト用の勤怠CSV取り込みを含む）のたびに
 *   その日の最新の打刻で判定し直すようにした（resync_day）。退勤打刻で割り当てたときだけ、
 *   事業名を退勤の完了メッセージで本人に知らせる（3q-5）。
 *
 * on_flag_changed() は呼び出し側（AttendanceFlagService）で月次提出後の編集ロックを確認済みの前提。
 * 自動割り当ては補助機能のため、失敗しても勤怠フラグの保存自体は失敗扱いにしない（戻り値は参考）。
 */
final class AutoAllocationService
{
    /**
     * このリクエストの退勤打刻で自動割り当てした事業名（user_id => [work_date => 事業名]）。
     * 退勤の完了メッセージ（3q-5）に使う。リクエストをまたいでは残さない。
     *
     * @var array<int, array<string, string>>
     */
    private static array $assigned_on_clock_out = [];

    /**
     * 勤怠フラグが変わった直後に呼ぶ。
     */
    public static function on_flag_changed(int $user_id, string $work_date, string $old_flag, string $new_flag): bool
    {
        $existing = ProjectHourRepository::for_date($user_id, $work_date);

        if ($new_flag === AttendanceFlagCalculator::PAID_LEAVE) {
            if (!AutoAllocationCalculator::can_replace($existing)) {
                return false; // 手で入力した行がある日は触らない
            }
            $business = BusinessRepository::default_for_paid_leave();
            $rows = AutoAllocationCalculator::paid_leave_rows(
                $business !== null && (int) $business['is_active'] === 1 ? (int) $business['business_id'] : null,
                WorkStartSettings::minutes(),
                (int) round(UserRepository::get_scheduled_work_hours($user_id) * 60)
            );
            return $rows !== [] && ProjectHourRepository::replace_day($user_id, $work_date, $rows);
        }

        if ($old_flag === AttendanceFlagCalculator::PAID_LEAVE && AutoAllocationCalculator::should_clear_on_flag_off($existing)) {
            return ProjectHourRepository::replace_day($user_id, $work_date, []);
        }

        return false;
    }

    /**
     * 退勤打刻の直後に呼ぶ（ims_timecard_clocked_out。日次勤怠の再計算より後の優先度で登録する）。
     * 判定は打刻の修正・追加・取り消しと同じ（resync_day）。割り当てたときだけ完了メッセージに事業名を添える。
     */
    public static function on_clocked_out(int $user_id, string $work_date): bool
    {
        // この退勤で割り当てたかどうかだけを完了メッセージに反映するため、前回の記録を消してから判定する
        unset(self::$assigned_on_clock_out[$user_id][$work_date]);

        $business_id = self::resync_day($user_id, $work_date);
        if ($business_id === null) {
            return false;
        }
        $business = BusinessRepository::find($business_id);
        self::$assigned_on_clock_out[$user_id][$work_date] = $business !== null ? (string) $business['business_name'] : '';
        return true;
    }

    /**
     * 打刻の修正・追加・取り消しの直後に呼ぶ（ims_timecard_punch_corrected / _added / _voided。
     * 日次勤怠の再計算より後の優先度で登録する）。テスト用の勤怠CSV取り込みも _added で届く。
     */
    public static function on_punch_changed(int $user_id, string $work_date): void
    {
        self::resync_day($user_id, $work_date);
    }

    /**
     * その日の通常勤務日の自動割り当てを、最新の打刻で判定し直して保存する（03 §3.3）。
     * 判定は AutoAllocationCalculator::resync_default_business()。
     * 補助機能のため、失敗しても打刻の処理は止めない（例外は握りつぶす）。
     *
     * @return int|null 行を作り直したときはその事業ID。何もしなかった・取り除いた・失敗したときは null
     */
    public static function resync_day(int $user_id, string $work_date): ?int
    {
        try {
            if (!MonthlySummaryService::is_editable($user_id, SalaryCycleSettings::year_month_for_date($work_date))) {
                return null; // 月次提出後（編集ロック中）は触らない
            }

            $daily = DailyAttendanceRepository::find($user_id, $work_date);
            $flag  = $daily !== null ? (string) $daily['attendance_flag'] : AttendanceFlagCalculator::NONE;
            $needs_work_allocation = $flag !== AttendanceFlagCalculator::PAID_LEAVE
                && !AttendanceFlagCalculator::requires_no_allocation($flag);

            $existing = [];
            foreach (ProjectHourRepository::for_date($user_id, $work_date) as $row) {
                $existing[] = [
                    'business_id'      => (int) $row['business_id'],
                    'start_minutes'    => ProjectHourCalculator::parse_minutes((string) $row['start_time']) ?? 0,
                    'end_minutes'      => ProjectHourCalculator::parse_minutes((string) $row['end_time']) ?? 0,
                    'is_auto_assigned' => (int) $row['is_auto_assigned'],
                ];
            }

            $default_business_id = null;
            $default_id = UserRepository::get_default_business_id($user_id);
            if ($default_id !== null) {
                $business = BusinessRepository::find($default_id);
                if ($business !== null && (int) $business['is_active'] === 1) {
                    $default_business_id = $default_id;
                }
            }

            $scheduled_minutes = (int) round(UserRepository::get_scheduled_work_hours($user_id) * 60);
            $raw = WorkTimeCalculator::calculate_day(
                TimecardRepository::logs_for_date($user_id, $work_date),
                $work_date,
                $scheduled_minutes,
                TimeRoundingSettings::minutes()
            );

            $result = AutoAllocationCalculator::resync_default_business($existing, $needs_work_allocation, $raw, $default_business_id);
            if ($result['action'] === AutoAllocationCalculator::CLEAR) {
                ProjectHourRepository::replace_day($user_id, $work_date, []);
                return null;
            }
            if ($result['action'] !== AutoAllocationCalculator::REPLACE) {
                return null;
            }
            if (!ProjectHourRepository::replace_day($user_id, $work_date, $result['rows'])) {
                return null;
            }
            return (int) $result['rows'][0]['business_id'];
        } catch (\Throwable $e) {
            return null; // ベストエフォート：事業別時間の割り当てで打刻・勤怠の処理を止めない
        }
    }

    /**
     * 退勤の完了メッセージに、自動割り当てした事業名を添える（3q-5。§3.3「退勤時の案内は確認のみ」）。
     * ims_timecard_punch_success_message フィルタ（02）に登録する。
     */
    public static function append_clock_out_message(string $message, string $punch_type, int $user_id, string $work_date): string
    {
        if ($punch_type !== 'clock_out') {
            return $message;
        }
        $name = self::assigned_business_name($user_id, $work_date);
        if ($name === null) {
            return $message;
        }
        return $message . sprintf('今日の事業別時間を「%s」で記録しました。ほかの事業でも働いた場合は、月次勤怠表で直してください。', $name);
    }

    /** このリクエストの退勤打刻で自動割り当てした事業名。無ければ null（3q-5 の完了メッセージ用）。 */
    public static function assigned_business_name(int $user_id, string $work_date): ?string
    {
        return self::$assigned_on_clock_out[$user_id][$work_date] ?? null;
    }
}
