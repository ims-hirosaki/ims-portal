<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Module\User\EmployeeRepository;
use IMS\Support\ApproverRoleCheck;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 「社員管理 > 月次提出状況」wp-admin画面（03_attendance_management.md §4.3 の簡略版。3f-4c）。
 *
 * 閲覧できる社員の指定年月の提出ステータスを一覧表示し、チェック承認・最終承認・差し戻しを
 * その場で行える最小実装。要件定義書§4.2のうち事業別色分けの監査用グリッド・PDF出力は
 * 未実装。弥生給与計算CSVのダウンロード（確定済みの社員分）は3i-2で追加した。
 *
 * 承認・差し戻しの権限判定・自己承認禁止・ステータス遷移の妥当性チェックは
 * すべて MonthlySummaryService に委譲し、ここでは行わない（AdminBusinessesPage と同方針）。
 *
 * 権限：画面は ims_approve（approver以上）。一覧に出す社員は visible_employees() で絞る
 * （approverは担当する社員と本人のみ、hr_admin以上は全員。勤務表の確認と同じ判定。修正管理表 A35）。承認・差し戻しボタンの表示は
 * 行ごとに MonthlySummaryService::can_check_approve() / can_final_approve() で判定し、
 * 担当外・権限外の社員には操作ボタンを出さない（サーバー側の判定が最終防衛）。
 */
final class AdminMonthlySubmissionsPage
{
    private const MENU_SLUG = 'ims-monthly-submissions';
    private const CAP       = 'ims_approve';
    private const NONCE     = 'ims_monthly_summary_action';
    private const CSV_NONCE = 'ims_monthly_yayoi_csv';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu']);
        add_action('admin_post_ims_monthly_check_approve', [self::class, 'handle_check_approve']);
        add_action('admin_post_ims_monthly_check_reject', [self::class, 'handle_check_reject']);
        add_action('admin_post_ims_monthly_final_approve', [self::class, 'handle_final_approve']);
        add_action('admin_post_ims_monthly_final_reject', [self::class, 'handle_final_reject']);
        add_action('admin_post_ims_monthly_cancel_confirmation', [self::class, 'handle_cancel_confirmation']);
        add_action('admin_post_ims_monthly_yayoi_csv', [self::class, 'handle_yayoi_csv']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            AdminMenu::ATTENDANCE_PARENT, // 「勤怠管理」（00 §4.4）。親と同じスラッグで先頭の項目になる
            '月次提出状況',
            '月次提出状況',
            self::CAP,
            self::MENU_SLUG,
            [self::class, 'render']
        );
    }

    public static function enqueue(string $hook): void
    {
        if (!str_contains($hook, self::MENU_SLUG)) {
            return;
        }
        wp_enqueue_style('ims-portal-tokens', IMS_PORTAL_URL . 'assets/css/ims-tokens.css', [], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-admin', IMS_PORTAL_URL . 'assets/css/admin.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-monthly-submissions', IMS_PORTAL_URL . 'assets/css/monthly-submissions.css', ['ims-admin'], IMS_PORTAL_VERSION);
    }

    // ── フォーム処理（admin-post.php） ─────────────────────────

    public static function handle_check_approve(): void
    {
        [$actor_id, $target_id, $year_month] = self::guarded_input();
        $result = MonthlySummaryService::check_approve($actor_id, $target_id, $year_month);
        self::finish($result, $year_month, 'check_approved');
    }

    public static function handle_check_reject(): void
    {
        [$actor_id, $target_id, $year_month] = self::guarded_input();
        $comment = sanitize_textarea_field(wp_unslash($_POST['comment'] ?? ''));
        $result  = MonthlySummaryService::check_reject($actor_id, $target_id, $year_month, $comment);
        self::finish($result, $year_month, 'check_rejected');
    }

    public static function handle_final_approve(): void
    {
        [$actor_id, $target_id, $year_month] = self::guarded_input();
        $result = MonthlySummaryService::final_approve($actor_id, $target_id, $year_month);
        self::finish($result, $year_month, 'final_approved');
    }

    /** 確定の取り消し（3n-4。§3.5 追記分）。判定・保存は MonthlySummaryService に委譲する。 */
    public static function handle_cancel_confirmation(): void
    {
        [$actor_id, $target_id, $year_month] = self::guarded_input();
        $returned = sanitize_key(wp_unslash($_POST['returned_status'] ?? ''));
        $reason   = sanitize_textarea_field(wp_unslash($_POST['reason'] ?? ''));
        $result   = MonthlySummaryService::cancel_confirmation($actor_id, $target_id, $year_month, $returned, $reason);
        self::finish($result, $year_month, 'confirmation_cancelled');
    }

    public static function handle_final_reject(): void
    {
        [$actor_id, $target_id, $year_month] = self::guarded_input();
        $comment = sanitize_textarea_field(wp_unslash($_POST['comment'] ?? ''));
        $result  = MonthlySummaryService::final_reject($actor_id, $target_id, $year_month, $comment);
        self::finish($result, $year_month, 'final_rejected');
    }

    /**
     * 弥生給与計算CSVのダウンロード（3i-2）。確定済みの社員分のみ。
     * 給与データを含むため、最終承認できる権限（人事管理担当者以上）に限る。
     */
    public static function handle_yayoi_csv(): void
    {
        self::guard();
        check_admin_referer(self::CSV_NONCE);
        if (!MonthlySummaryService::can_final_approve()) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }

        $year_month = sanitize_text_field(wp_unslash($_GET['year_month'] ?? ''));
        if (!MonthlySummaryCalculator::is_valid_year_month($year_month)) {
            self::redirect(self::resolve_month(), 'error', '対象年月の形式が正しくありません。');
            return;
        }

        $result = YayoiCsvExportService::collect($year_month);
        if ($result['rows'] === []) {
            self::redirect($year_month, 'error', 'この月に確定済みの社員がいないため、CSVを作成できません。');
            return;
        }

        $body = YayoiCsvExportService::csv($result['rows']);

        nocache_headers();
        header('Content-Type: text/csv; charset=Shift_JIS');
        header('Content-Disposition: attachment; filename="' . YayoiCsvExportService::filename($year_month) . '"');
        header('Content-Length: ' . strlen($body));
        echo $body; // Shift-JISのバイト列をそのまま出力する（HTMLではないためエスケープしない）
        exit;
    }

    /** @return array{0:int, 1:int, 2:string} */
    private static function guarded_input(): array
    {
        self::guard();
        check_admin_referer(self::NONCE);

        $target_id  = (int) ($_POST['user_id'] ?? 0);
        $year_month = sanitize_text_field(wp_unslash($_POST['year_month'] ?? ''));
        return [get_current_user_id(), $target_id, $year_month];
    }

    /**
     * 処理後の戻り先。勤務表の確認の見出しから操作したとき（return_to=grid。4aj）は、その社員の勤務表の確認へ戻す。
     *
     * @param true|\WP_Error $result
     */
    private static function finish($result, string $year_month, string $success_msg): void
    {
        $status = is_wp_error($result) ? 'error' : 'success';
        $msg    = is_wp_error($result) ? $result->get_error_message() : $success_msg;

        $target_id = (int) ($_POST['user_id'] ?? 0);
        if (sanitize_key(wp_unslash($_POST['return_to'] ?? '')) === 'grid' && $target_id > 0 && MonthlySummaryCalculator::is_valid_year_month($year_month)) {
            wp_safe_redirect(add_query_arg([
                'ims_notice' => $status,
                'ims_msg'    => rawurlencode($msg),
            ], AdminAttendanceGridPage::url($target_id, $year_month, sanitize_key(wp_unslash($_POST['return_tab'] ?? '')))));
            exit;
        }
        self::redirect($year_month, $status, $msg);
    }

    // ── 画面描画 ───────────────────────────────────────────

    public static function render(): void
    {
        self::guard();

        $year_month = self::resolve_month();
        $actor_id   = get_current_user_id();
        $employees  = self::visible_employees(EmployeeRepository::list_employees(), $actor_id);
        // 確認者の印（5x-2）：直せるのは人事管理担当者以上なので、その人にだけ出す
        $approver_notes = MonthlySummaryService::can_final_approve() ? self::approver_notes($employees) : [];
        ?>
        <div class="wrap ims-admin">
            <h1>月次提出状況</h1>
            <p class="ims-note">
                各社員の月次勤務表の提出・承認状況を確認できます。チェック承認は担当のチェック者、
                最終承認は人事管理担当者以上が行えます。自分自身の月度は承認できません。
                <?php if (!MonthlySummaryService::can_final_approve()) : ?>
                    <br>表示されるのは、あなたが確認者になっている社員と、あなた自身です。
                <?php endif; ?>
            </p>
            <?php self::render_notice(); ?>
            <?php if ($approver_notes !== []) : ?>
                <div class="notice notice-warning inline ims-ms-approver-notice"><p>
                    <strong><?php echo esc_html(sprintf('確認者に注意が必要な社員が %d 人います。', count($approver_notes))); ?></strong><br>
                    「承認できません」の社員は、このままではチェック承認が止まります。確認者の編集画面で、権限グループを「承認者」以上に変えてください（退職している場合は、別の確認者を選んでください）。<br>
                    「未設定」の社員は、人事管理担当者がチェック承認します。上長に任せる場合は、その社員の編集画面の「申請の承認者設定」で確認者を選んでください。
                </p></div>
            <?php endif; ?>
            <?php self::render_month_nav($year_month); ?>
            <?php self::render_csv_download($year_month); ?>

            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>社員番号</th>
                        <th>氏名</th>
                        <th>確認者</th>
                        <th>ステータス</th>
                        <th>差し戻し理由</th>
                        <th class="col-ops">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($employees)) : ?>
                        <tr><td colspan="6" class="ims-empty">該当する社員がいません。</td></tr>
                    <?php endif; ?>
                    <?php foreach ($employees as $u) :
                        $target_id = $u->ID;
                        $code      = get_user_meta($target_id, 'employee_code', true);
                        $status    = MonthlySummaryService::status_summary($target_id, $year_month);
                        ?>
                        <tr>
                            <td><?php echo esc_html($code !== '' ? $code : '—'); ?></td>
                            <td>
                                <strong><?php echo esc_html($u->display_name); ?></strong>
                                <br><a href="<?php echo esc_url(AdminAttendanceGridPage::url($target_id, $year_month)); ?>">勤務表を見る</a>
                            </td>
                            <td><?php self::render_approver_cell($target_id, $approver_notes[$target_id] ?? null); ?></td>
                            <td>
                                <span class="ims-chip" style="<?php echo esc_attr(self::status_chip_style($status['status'])); ?>">
                                    <?php echo esc_html($status['label']); ?>
                                </span>
                            </td>
                            <td><?php echo $status['rejection_comment'] ? esc_html($status['rejection_comment']) : '—'; ?></td>
                            <td class="col-ops"><?php self::render_actions($actor_id, $target_id, $year_month, $status); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /**
     * 一覧に出してよい社員だけに絞る（§3.4「閲覧」。修正管理表 A35）。提出状況と差し戻し理由も、勤務表と同じ範囲にする。
     *
     * @param array<int, \WP_User> $employees
     * @return array<int, \WP_User>
     */
    public static function visible_employees(array $employees, int $actor_id): array
    {
        return array_values(array_filter(
            $employees,
            static fn(\WP_User $u): bool => MonthlySummaryService::can_view_month($actor_id, (int) $u->ID)
        ));
    }

    /**
     * 確認者が未設定か、承認できない状態の社員（5x-2）。退職者は除く。
     * 未設定の印は、一般社員・承認者にだけ出す（人事管理担当者以上の本人は除く）。
     *
     * @param array<int, \WP_User> $employees
     * @return array<int, string> 社員の user_id => 一覧に出す短い印
     */
    private static function approver_notes(array $employees): array
    {
        $notes = [];
        foreach ($employees as $u) {
            $uid = (int) $u->ID;
            if (UserRepository::is_retired($uid)) {
                continue;
            }
            $first = (int) UserRepository::get_first_approver_id($uid);
            if ($first > 0) {
                $note = UserRepository::approver_problem($first, ApproverRoleCheck::FIRST, true);
            } else {
                // 人事管理担当者以上の本人の月は、ほかの人事管理担当者が承認する運用が多いので、未設定でも印を出さない
                $note = $u->has_cap(ApproverRoleCheck::FINAL_CAP) ? null : ApproverRoleCheck::FIRST_UNSET;
            }
            if ($note !== null) {
                $notes[$uid] = $note;
            }
        }
        return $notes;
    }

    private static function render_approver_cell(int $target_id, ?string $note): void
    {
        $first = (int) UserRepository::get_first_approver_id($target_id);
        $user  = $first > 0 ? get_userdata($first) : false;
        if ($user) {
            echo esc_html((string) $user->display_name);
        } elseif ($note === null) {
            echo '<span class="ims-sub">未設定</span>';
        }
        if ($note !== null) {
            echo '<p class="ims-ms-approver-warn">' . esc_html($note) . '</p>';
        }
    }

    /** 弥生給与計算CSVのダウンロード欄（人事管理担当者以上のみ表示。3i-2）。 */
    private static function render_csv_download(string $year_month): void
    {
        if (!MonthlySummaryService::can_final_approve()) {
            return;
        }

        $result = YayoiCsvExportService::collect($year_month, false);
        $url    = wp_nonce_url(add_query_arg([
            'action'     => 'ims_monthly_yayoi_csv',
            'year_month' => $year_month,
        ], admin_url('admin-post.php')), self::CSV_NONCE);
        ?>
        <div class="ims-note">
            <strong>弥生給与計算用のファイル・印刷用の勤務表</strong><br>
            この月が「確定済み」になっている社員の勤怠を、弥生給与計算に取り込めるファイル（CSV）で保存します。
            欠勤日数はすべて0で出力されるため、弥生給与計算の画面で入力してください。<br>
            <?php if ($result['count'] > 0) : ?>
                <a class="button button-primary" href="<?php echo esc_url($url); ?>">
                    <?php echo esc_html(sprintf('CSVをダウンロード（%d名分）', $result['count'])); ?>
                </a>
                <a class="button" href="<?php echo esc_url(AttendancePrintPage::url($year_month)); ?>" target="_blank" rel="noopener">
                    勤務表を印刷・PDF保存（確定済みの全員分）
                </a>
            <?php else : ?>
                <span class="ims-sub">この月に確定済みの社員はまだいません。</span>
            <?php endif; ?>
            <?php do_action('ims_monthly_submissions_downloads', $year_month); // 04（交通費・車両借り上げ）などのダウンロード ?>
            <?php if ($result['missing_code'] !== []) : ?>
                <br><span class="ims-sub">
                    <?php echo esc_html('社員番号が登録されていないため、次の方はファイルに含まれません：' . implode('、', $result['missing_code'])); ?>
                </span>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * 勤務表の確認の見出しに出す承認・差し戻しのボタン（4aj）。一覧と同じ判定・同じ処理を使い、処理後は勤務表の確認へ戻る。
     * 操作できるものが無いとき（自分の勤務表・担当外・権限外・ステータスが対象外）は何も出さない。
     *
     * @param array{status:string, label:string, is_editable:bool, rejection_comment:?string} $status
     */
    public static function render_actions_for_grid(int $target_id, string $year_month, array $status, string $tab): void
    {
        ob_start();
        self::render_actions(get_current_user_id(), $target_id, $year_month, $status, $tab);
        $html = (string) ob_get_clean();
        if (str_contains($html, '<form')) {
            echo '<div class="ims-ag-admin-actions">' . $html . '</div>'; // 中身は render_actions 側でエスケープ済み
        }
    }

    /**
     * @param array{status:string, label:string, is_editable:bool, rejection_comment:?string} $status
     * @param string|null $return_tab 勤務表の確認から操作するときの戻り先タブ（null なら一覧へ戻る）
     */
    private static function render_actions(int $actor_id, int $target_id, string $year_month, array $status, ?string $return_tab = null): void
    {
        if ($actor_id === $target_id) {
            echo '<span class="ims-sub">—</span>';
            return;
        }

        if ($status['status'] === MonthlySummaryCalculator::SUBMITTED
            && MonthlySummaryService::can_check_approve($actor_id, $target_id)
        ) {
            self::render_action_forms($target_id, $year_month, 'ims_monthly_check_approve', 'ims_monthly_check_reject', 'チェック承認', $return_tab);
            return;
        }

        if ($status['status'] === MonthlySummaryCalculator::CHECKED
            && MonthlySummaryService::can_final_approve()
        ) {
            self::render_action_forms($target_id, $year_month, 'ims_monthly_final_approve', 'ims_monthly_final_reject', '最終承認', $return_tab);
            return;
        }

        if ($status['status'] === MonthlySummaryCalculator::CONFIRMED
            && MonthlySummaryService::can_cancel_confirmation($actor_id, $target_id)
        ) {
            self::render_cancel_form($target_id, $year_month, $return_tab);
            return;
        }

        echo '<span class="ims-sub">—</span>';
    }

    /**
     * 確定の取り消しフォーム（3n-4）。誤操作を防ぐため、普段は折りたたんでおく。
     * 設定「確定の取り消しを許可する」がオフのときは出さない（MonthlySummaryService::can_cancel_confirmation()）。
     */
    private static function render_cancel_form(int $target_id, string $year_month, ?string $return_tab = null): void
    {
        ?>
        <details class="ims-cancel-confirmation">
            <summary>確定を取り消す</summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                  onsubmit="return confirm('この月の確定を取り消します。よろしいですか？\n（取り消した記録は残ります）');">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="action" value="ims_monthly_cancel_confirmation">
                <input type="hidden" name="user_id" value="<?php echo (int) $target_id; ?>">
                <input type="hidden" name="year_month" value="<?php echo esc_attr($year_month); ?>">
                <?php self::render_return_fields($return_tab); ?>
                <?php foreach (ConfirmationCancelCalculator::RETURN_TARGETS as $i => $target) : ?>
                    <label style="display:block;">
                        <input type="radio" name="returned_status" value="<?php echo esc_attr($target); ?>" <?php checked($i, 0); ?> required>
                        <?php echo esc_html(ConfirmationCancelCalculator::return_label($target)); ?>
                    </label>
                <?php endforeach; ?>
                <textarea name="reason" rows="2" class="ims-reject-comment" placeholder="取り消す理由（必須）" required></textarea>
                <button type="submit" class="button button-small ims-btn-del">確定を取り消す</button>
            </form>
        </details>
        <?php
    }

    /** 勤務表の確認から操作したときの戻り先（4aj）。 */
    private static function render_return_fields(?string $return_tab): void
    {
        if ($return_tab === null) {
            return;
        }
        echo '<input type="hidden" name="return_to" value="grid">';
        echo '<input type="hidden" name="return_tab" value="' . esc_attr($return_tab) . '">';
    }

    private static function render_action_forms(int $target_id, string $year_month, string $approve_action, string $reject_action, string $approve_label, ?string $return_tab = null): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ims-inline-form"
              onsubmit="return confirm('<?php echo esc_js($approve_label . 'します。よろしいですか？'); ?>');">
            <?php wp_nonce_field(self::NONCE); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr($approve_action); ?>">
            <input type="hidden" name="user_id" value="<?php echo (int) $target_id; ?>">
            <input type="hidden" name="year_month" value="<?php echo esc_attr($year_month); ?>">
            <?php self::render_return_fields($return_tab); ?>
            <button type="submit" class="button button-primary button-small"><?php echo esc_html($approve_label); ?></button>
        </form>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
              onsubmit="return confirm('差し戻します。よろしいですか？');">
            <?php wp_nonce_field(self::NONCE); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr($reject_action); ?>">
            <input type="hidden" name="user_id" value="<?php echo (int) $target_id; ?>">
            <input type="hidden" name="year_month" value="<?php echo esc_attr($year_month); ?>">
            <?php self::render_return_fields($return_tab); ?>
            <textarea name="comment" rows="2" class="ims-reject-comment" placeholder="差し戻し理由（必須）" required></textarea>
            <button type="submit" class="button button-small ims-btn-del">差し戻す</button>
        </form>
        <?php
    }

    /** 画面表示用のステータス別チップ色（非技術者向け。§4.3「ステータス別に色分けしたバッジ」）。 */
    private static function status_chip_style(string $status): string
    {
        return match ($status) {
            MonthlySummaryCalculator::SUBMITTED,
            MonthlySummaryCalculator::CHECKED             => 'background:var(--gold-tint);color:var(--gold);',
            MonthlySummaryCalculator::CONFIRMED            => 'background:var(--moss-tint);color:var(--moss);',
            MonthlySummaryCalculator::REJECTED_BY_CHECKER,
            MonthlySummaryCalculator::REJECTED_BY_ADMIN    => 'background:var(--vermillion-tint);color:var(--vermillion);',
            default                                         => 'background:var(--line-soft);color:var(--sub);',
        };
    }

    private static function render_month_nav(string $year_month): void
    {
        [$year, $month] = array_map('intval', explode('-', $year_month));
        $prev = self::adjacent_month($year_month, -1);
        $next = self::adjacent_month($year_month, 1);
        ?>
        <p class="ims-list-filter">
            <a class="button" href="<?php echo esc_url(self::month_url($prev)); ?>">‹ 前の月</a>
            <strong><?php echo esc_html(sprintf('%d年%d月分', $year, $month)); ?></strong>
            <a class="button" href="<?php echo esc_url(self::month_url($next)); ?>">次の月 ›</a>
        </p>
        <?php
    }

    private static function adjacent_month(string $year_month, int $offset): string
    {
        [$year, $month] = array_map('intval', explode('-', $year_month));
        $ts = mktime(0, 0, 0, $month + $offset, 1, $year);
        return date('Y-m', $ts);
    }

    private static function month_url(string $ym): string
    {
        return add_query_arg(['page' => self::MENU_SLUG, 'ym' => $ym], admin_url('admin.php'));
    }

    /** 表示対象の年月（'Y-m'）。?ym=YYYY-MM を受け、不正なら締め日設定に基づく今日時点の対象年月。 */
    private static function resolve_month(): string
    {
        $ym = isset($_GET['ym']) ? sanitize_text_field(wp_unslash((string) $_GET['ym'])) : '';
        if (MonthlySummaryCalculator::is_valid_year_month($ym)) {
            return $ym;
        }
        return SalaryCycleSettings::year_month_for_date(current_time('Y-m-d'));
    }

    /** 処理結果の通知。勤務表の確認（4aj）からも使う。 */
    public static function render_notice(): void
    {
        $status = sanitize_key($_GET['ims_notice'] ?? '');
        if ($status === '') {
            return;
        }
        $msg = sanitize_text_field(wp_unslash($_GET['ims_msg'] ?? ''));

        $labels = [
            'check_approved' => 'チェック承認しました。',
            'check_rejected' => '差し戻しました。',
            'final_approved' => '最終承認しました。',
            'final_rejected' => '差し戻しました。',
            'confirmation_cancelled' => '確定を取り消しました。',
        ];
        $text  = $labels[$msg] ?? $msg;
        $class = $status === 'success' ? 'notice-success' : 'notice-error';
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($text) . '</p></div>';
    }

    private static function guard(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }

    private static function redirect(string $year_month, string $status, string $msg): void
    {
        wp_safe_redirect(add_query_arg([
            'page'       => self::MENU_SLUG,
            'ym'         => $year_month,
            'ims_notice' => $status,
            'ims_msg'    => rawurlencode($msg),
        ], admin_url('admin.php')));
        exit;
    }
}
