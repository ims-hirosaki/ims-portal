<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Module\Timecard\PunchService;
use IMS\Module\Timecard\StatusCalculator;
use IMS\Support\Capabilities;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 月次締め・提出・承認フローのサービス（03_attendance_management.md §3.4）。
 * 3f-1で提出、3f-2でチェック者承認・差し戻しを追加した。
 *
 * 権限判定・自己承認禁止・ステータス遷移の妥当性チェックはすべてここに集約し、
 * MonthlySummaryRepository は保存だけを行う（AttendanceFlagService等と同方針）。
 *
 * 操作権限マトリクス（§3.4）：
 *   提出             … 本人可／hr_admin・administratorは全員分可
 *   チェック者承認・差し戻し … 担当者（first_approver_id）のみ可／hr_admin・administratorは全員分可
 *   最終承認・差し戻し       … hr_admin・administratorのみ可
 * 自己承認の禁止：チェック者・最終管理者は自身が提出者である月度を承認できない
 *   （01モジュールの first_approver_id 自己設定禁止制約と連動。§3.4）。
 *
 * 3f-3で最終承認・差し戻しを追加した。これにより Module\Timecard\MonthlyClosing が
 * 締め後ロックの判定に使う confirmed ステータスが実際に立つようになる。
 */
final class MonthlySummaryService
{
    /**
     * 指定ユーザー・年月の月次勤務表を提出する（新規提出・再提出とも）。
     *
     * 提出時に、その月度の事業別時間割当てが未入力の日が無いかをチェックする（§3.3）。
     * 1日でも未入力があれば提出をブロックし、該当日の一覧を返す。
     *
     * @return true|\WP_Error
     */
    public static function submit(int $actor_id, int $target_user_id, string $year_month)
    {
        if (!MonthlySummaryCalculator::is_valid_year_month($year_month)) {
            return new \WP_Error('validation', '対象年月の形式が正しくありません。');
        }
        if (!self::can_submit($actor_id, $target_user_id)) {
            return new \WP_Error('forbidden', 'この月度を提出する権限がありません。');
        }

        $existing = MonthlySummaryRepository::find($target_user_id, $year_month);
        $current_status = $existing !== null ? (string) $existing['status'] : MonthlySummaryCalculator::DRAFT;
        if (!in_array($current_status, MonthlySummaryCalculator::SUBMITTABLE_FROM, true)) {
            return new \WP_Error('invalid_status', 'この月度は現在提出できる状態ではありません。');
        }

        $grid = AttendanceGridService::month_data($target_user_id, $year_month);

        // A53：対象期間が終わる前は受け付けない（提出後の打刻で、提出済みの数字が変わらないように）
        $too_early = self::submission_period_error($target_user_id, $grid);
        if ($too_early !== null) {
            return new \WP_Error('period_not_ended', $too_early);
        }

        $unallocated_dates = [];
        foreach ($grid['days'] as $date => $day) {
            if ($day['needs_allocation']) {
                $unallocated_dates[] = $date;
            }
        }
        if ($unallocated_dates !== []) {
            return new \WP_Error(
                'unallocated_days',
                '事業別時間が未入力の日があります（' . count($unallocated_dates) . '日）：' . implode('、', $unallocated_dates),
                $unallocated_dates
            );
        }

        // 04（交通費）などが提出をブロックする受け口。WP_Error を返すと提出しない。
        $blocked = apply_filters('ims_monthly_summary_submit_check', null, $target_user_id, $year_month);
        if (is_wp_error($blocked)) {
            return $blocked;
        }

        $totals = MonthlySummaryCalculator::aggregate($grid['days']);

        if (!MonthlySummaryRepository::submit($target_user_id, $year_month, $totals)) {
            return new \WP_Error('db_error', '提出の保存に失敗しました。');
        }

        return true;
    }

    /**
     * 対象期間が終わっていないなどで、まだ提出できない理由（提出できるなら null。A53）。
     * 提出の処理と、画面の提出ボタンの両方で使う。
     *
     * @param array{period:array{end:string}, days:array<string, array<string, mixed>>} $grid AttendanceGridService::month_data()
     */
    public static function submission_period_error(int $user_id, array $grid): ?string
    {
        $end  = (string) $grid['period']['end'];
        $last = $grid['days'][$end] ?? null;

        // いま退勤を押したら、どの日の勤務になるか（日をまたぐ勤務の判定は打刻と同じ）
        $current = $grid['days'][PunchService::resolve_work_date($user_id, StatusCalculator::CLOCK_OUT, (int) current_time('timestamp'))] ?? null;
        $working = $current !== null && $current['clock_in_minutes'] !== null && $current['clock_out_minutes'] === null;

        return SubmissionPeriodRule::error(current_time('Y-m-d'), $end, ($last['clock_out_minutes'] ?? null) !== null, $working);
    }

    /** 提出できるか（本人、またはhr_admin以上）。 */
    public static function can_submit(int $actor_id, int $target_user_id): bool
    {
        return $actor_id === $target_user_id || Capabilities::can_manage_users();
    }

    /**
     * 指定ユーザー・年月の勤怠グリッド（勤怠フラグ・事業別時間割当て）を
     * 編集できる状態か（§4.1「ステータスが submitted 以降はグリッド全セルを
     * 読み取り専用にする」）。未提出（該当データなし）・差し戻し中は編集可。
     */
    public static function is_editable(int $user_id, string $year_month): bool
    {
        $existing = MonthlySummaryRepository::find($user_id, $year_month);
        $status   = $existing !== null ? (string) $existing['status'] : MonthlySummaryCalculator::DRAFT;
        return in_array($status, MonthlySummaryCalculator::SUBMITTABLE_FROM, true);
    }

    /** 指定ユーザー・年月の現在のステータス（未提出はdraft扱い）。 */
    public static function current_status(int $user_id, string $year_month): string
    {
        $existing = MonthlySummaryRepository::find($user_id, $year_month);
        return $existing !== null ? (string) $existing['status'] : MonthlySummaryCalculator::DRAFT;
    }

    /**
     * 画面表示用の状態まとめ（グリッド画面のステータスバナー用。3f-4b）。
     *
     * @return array{status:string, label:string, is_editable:bool, rejection_comment:?string}
     */
    public static function status_summary(int $user_id, string $year_month): array
    {
        $existing = MonthlySummaryRepository::find($user_id, $year_month);
        $status   = $existing !== null ? (string) $existing['status'] : MonthlySummaryCalculator::DRAFT;

        return [
            'status'            => $status,
            'label'             => MonthlySummaryCalculator::label($status),
            'is_editable'       => in_array($status, MonthlySummaryCalculator::SUBMITTABLE_FROM, true),
            // 差し戻し中だけ出す（再提出後に以前の理由が残って見えないように。4al）
            'rejection_comment' => MonthlySummaryCalculator::visible_rejection_comment($status, $existing['rejection_comment'] ?? null),
        ];
    }

    /**
     * チェック者承認（submitted → checked）。
     *
     * @return true|\WP_Error
     */
    public static function check_approve(int $actor_id, int $target_user_id, string $year_month)
    {
        return self::run_check_transition($actor_id, $target_user_id, $year_month, static function (int $id) use ($actor_id): bool {
            return MonthlySummaryRepository::check_approve($id, $actor_id);
        });
    }

    /**
     * チェック者差し戻し（submitted → rejected_by_checker）。差し戻し理由は必須（§3.4）。
     *
     * @return true|\WP_Error
     */
    public static function check_reject(int $actor_id, int $target_user_id, string $year_month, string $comment)
    {
        $comment = trim($comment);
        if ($comment === '') {
            return new \WP_Error('validation', '差し戻し理由を入力してください。');
        }

        return self::run_check_transition($actor_id, $target_user_id, $year_month, static function (int $id) use ($actor_id, $comment): bool {
            return MonthlySummaryRepository::check_reject($id, $actor_id, $comment);
        });
    }

    /**
     * チェック者承認・差し戻し共通の前処理（権限・自己承認禁止・ステータス検証）を行い、
     * 検証を通過したら $save コールバック（Repository呼び出し）を実行する。
     *
     * @param callable(int): bool $save
     * @return true|\WP_Error
     */
    private static function run_check_transition(int $actor_id, int $target_user_id, string $year_month, callable $save)
    {
        if (!MonthlySummaryCalculator::is_valid_year_month($year_month)) {
            return new \WP_Error('validation', '対象年月の形式が正しくありません。');
        }
        if ($actor_id === $target_user_id) {
            return new \WP_Error('forbidden_self', '自身が提出者である月次データを承認・差し戻しすることはできません。');
        }
        if (!self::can_check_approve($actor_id, $target_user_id)) {
            return new \WP_Error('forbidden', 'この月度をチェック承認する権限がありません。');
        }

        $existing = MonthlySummaryRepository::find($target_user_id, $year_month);
        if ($existing === null || (string) $existing['status'] !== MonthlySummaryCalculator::SUBMITTED) {
            return new \WP_Error('invalid_status', 'この月度は現在チェック承認できる状態ではありません。');
        }

        if (!$save((int) $existing['id'])) {
            return new \WP_Error('db_error', '保存に失敗しました。');
        }

        return true;
    }

    /**
     * チェック者承認・差し戻しの役割上の権限があるか（自己承認禁止は別途チェックする）。
     * hr_admin・administratorは全員分可。approverは対象者の担当チェック者（first_approver_id）
     * のときのみ可（§3.4）。
     */
    public static function can_check_approve(int $actor_id, int $target_user_id): bool
    {
        if (Capabilities::can_manage_users()) {
            return true;
        }
        if (Capabilities::can_approve()) {
            return UserRepository::get_first_approver_id($target_user_id) === $actor_id;
        }
        return false;
    }

    /**
     * 最終承認（checked → confirmed）。
     *
     * 3g：確定の瞬間に給与条件のスナップショット（snapshot_base_salary / snapshot_allowances）を
     * 01モジュールの wp_salary_history / wp_user_allowances から取得し、ステータス変更と同じ
     * 1回の更新で書き込む（§3.5「取得タイミングは confirmed 実行の瞬間のみ」）。
     * これにより、確定後に昇給・手当変更があっても確定済み月度の給与条件は変わらない。
     *
     * 修正管理表 A4：月の合計（total_*）も、この時点の日別データから計算し直して同じ更新で保存する。
     * 提出後に人事・管理者が打刻を直した分（A5。確認を経て直せる）が、最終承認・弥生CSVに反映されるように。
     * 計算は提出時と同じ MonthlySummaryCalculator::aggregate()。
     *
     * 5ac-4：在宅ワーク手当（日数 × その月度の日額）も同じ更新で固定する。在宅の日があるのに日額が未設定なら、
     * 0円のまま確定してしまわないよう承認を止める（支給しない場合は日額を0円で登録する）。
     *
     * @return true|\WP_Error
     */
    public static function final_approve(int $actor_id, int $target_user_id, string $year_month)
    {
        return self::run_final_transition($actor_id, $target_user_id, $year_month, static function (int $id) use ($actor_id, $target_user_id, $year_month) {
            $days   = AttendanceGridService::month_data($target_user_id, $year_month)['days'];
            $remote = RemoteAllowanceCalculator::calculate(RemoteWorkCalculator::counts($days), RemoteAllowanceRepository::rates_for_month($year_month));
            if ($remote['is_unset']) {
                return new \WP_Error('remote_allowance_unset', '在宅勤務の日がありますが、在宅ワーク手当の日額が設定されていません。「ポータル設定 > 在宅ワーク手当」で、' . $year_month . '月度から使う日額を登録してから承認してください（支給しない場合は0円で登録します）。');
            }

            // 対象月末日時点の基本給・手当（集計表の見込み表示と同じ取得処理。4af）
            $values          = SalarySnapshotRepository::values_for_month($target_user_id, $year_month);
            $base_salary     = $values['base_salary'];
            $allowances_json = $values['allowances_json'];

            // 04（交通費・車両借り上げ）の事業別集計も、確定の瞬間に固定する（04 §3.4）。返り値は JSON 文字列（無ければ null）。
            $travel_json = apply_filters('ims_monthly_summary_final_snapshot', null, $target_user_id, $year_month);

            // 月の合計を、承認する時点の日別データで計算し直す（A4）
            $totals = MonthlySummaryCalculator::aggregate($days);

            return MonthlySummaryRepository::final_approve($id, $actor_id, $base_salary, $allowances_json, is_string($travel_json) ? $travel_json : null, $totals, RemoteAllowanceCalculator::to_json($remote));
        });
    }

    /**
     * 最終差し戻し（checked → rejected_by_admin）。差し戻し理由は必須（§3.4）。
     * confirmed からの差し戻しはUI上提供しない（§3.5）ため、対象は checked のみ。
     *
     * @return true|\WP_Error
     */
    public static function final_reject(int $actor_id, int $target_user_id, string $year_month, string $comment)
    {
        $comment = trim($comment);
        if ($comment === '') {
            return new \WP_Error('validation', '差し戻し理由を入力してください。');
        }

        return self::run_final_transition($actor_id, $target_user_id, $year_month, static function (int $id) use ($actor_id, $comment): bool {
            return MonthlySummaryRepository::final_reject($id, $actor_id, $comment);
        });
    }

    /**
     * 最終承認・差し戻し共通の前処理（権限・自己承認禁止・ステータス検証）。
     *
     * @param callable(int): (bool|\WP_Error) $save
     * @return true|\WP_Error
     */
    private static function run_final_transition(int $actor_id, int $target_user_id, string $year_month, callable $save)
    {
        if (!MonthlySummaryCalculator::is_valid_year_month($year_month)) {
            return new \WP_Error('validation', '対象年月の形式が正しくありません。');
        }
        if ($actor_id === $target_user_id) {
            return new \WP_Error('forbidden_self', '自身が提出者である月次データを承認・差し戻しすることはできません。');
        }
        if (!self::can_final_approve()) {
            return new \WP_Error('forbidden', 'この月度を最終承認する権限がありません。');
        }

        $existing = MonthlySummaryRepository::find($target_user_id, $year_month);
        if ($existing === null || (string) $existing['status'] !== MonthlySummaryCalculator::CHECKED) {
            return new \WP_Error('invalid_status', 'この月度は現在最終承認できる状態ではありません。');
        }

        $saved = $save((int) $existing['id']);
        if ($saved instanceof \WP_Error) {
            return $saved;
        }
        if (!$saved) {
            return new \WP_Error('db_error', '保存に失敗しました。');
        }

        return true;
    }

    /**
     * 確定（最終承認）の取り消し（confirmed → rejected_by_admin / checked。§3.5 追記分。3n-3）。
     * 人事管理担当者以上のみ。自分自身の月度は取り消せない（自己承認禁止と同じ扱い）。
     * 「確定の取り消しを許可する」設定がオフのときは受け付けない。
     *
     * @return true|\WP_Error
     */
    public static function cancel_confirmation(int $actor_id, int $target_user_id, string $year_month, string $returned_status, string $reason)
    {
        if (!MonthlySummaryCalculator::is_valid_year_month($year_month)) {
            return new \WP_Error('validation', '対象年月の形式が正しくありません。');
        }
        if ($actor_id === $target_user_id) {
            return new \WP_Error('forbidden_self', '自身の月次データの確定は取り消せません。');
        }
        if (!self::can_final_approve()) {
            return new \WP_Error('forbidden', 'この月度の確定を取り消す権限がありません。');
        }

        $existing = MonthlySummaryRepository::find($target_user_id, $year_month);
        $error = ConfirmationCancelCalculator::validate(
            ConfirmationCancelSettings::is_allowed(),
            $existing !== null ? (string) $existing['status'] : MonthlySummaryCalculator::DRAFT,
            $returned_status,
            $reason
        );
        if ($error !== null) {
            return new \WP_Error($error[0], $error[1]);
        }

        $now = current_time('mysql');
        $ok  = MonthlySummaryRepository::cancel_confirmation(
            (int) $existing['id'],
            ConfirmationCancelCalculator::log_row($existing, $returned_status, $reason, $actor_id, $now),
            ConfirmationCancelCalculator::summary_update($returned_status, $reason, $actor_id, $now)
        );
        if (!$ok) {
            return new \WP_Error('db_error', '取り消しの保存に失敗しました。画面を読み込み直して、状態を確認してください。');
        }

        return true;
    }

    /** 確定を取り消せるか（画面にボタンを出すかどうか。最終的な判定は cancel_confirmation() で行う）。 */
    public static function can_cancel_confirmation(int $actor_id, int $target_user_id): bool
    {
        return $actor_id !== $target_user_id
            && self::can_final_approve()
            && ConfirmationCancelSettings::is_allowed();
    }

    /**
     * 指定社員の月次勤務表を閲覧できるか（§3.4 操作権限マトリクス「閲覧」。3j-1）。
     * 本人・担当チェック者（first_approver_id）・hr_admin以上は可。
     * 承認できるかどうかとは別（自己承認禁止は閲覧には適用しない）。
     */
    public static function can_view_month(int $actor_id, int $target_user_id): bool
    {
        return $actor_id === $target_user_id
            || self::can_check_approve($actor_id, $target_user_id)
            || self::can_final_approve();
    }

    /**
     * 最終承認・差し戻しの役割上の権限があるか（自己承認禁止は別途チェックする）。
     * hr_admin・administratorのみ可（§3.4。締め処理の実行権限 ims_run_closing を流用する）。
     */
    public static function can_final_approve(): bool
    {
        return Capabilities::can_run_closing();
    }
}
