<?php

declare(strict_types=1);

namespace IMS\Module\User;

use IMS\Module\User\Auth\GoogleDomain;
use IMS\Module\User\Auth\GoogleOAuth;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WordPress 標準のユーザー編集画面に、業務用カードセクションを差し込む
 * （01_user_management.md §5.1.1）。コアのメール・氏名・パスワード管理はそのまま活用し、
 * 業務項目（社員番号・認証方式・所属・承認者・給与手当）だけを追加する。
 *
 * カード構成：
 *   ① 基本情報・ログイン設定（社員番号・認証方式）
 *   ② 所属情報（所属/部署/役職/職種/雇用形態/在籍状況/所定労働時間/
 *      入社日・退職日・週の所定労働日数・年間の所定労働日数 … 有給の計算に使う。09 §3.2）
 *   ③ 申請の承認者設定（確認者・最終承認者）
 *   ④ 給与・手当設定（ims_view_salary 権限保有者のみ表示・保存）
 *
 * 検証は user_profile_update_errors で行う。保存は、edit_user_profile_update / personal_options_update で
 * 印を付け（DeferredProfileSave）、エラーが1つも無いときだけ届く profile_update で行う（修正管理表 A7。
 * 以前は検証より先に保存が走り、エラーが出ても業務項目は保存されていた）。
 * これらは WordPress コアが update-user nonce を検証した後にのみ発火する。
 */
final class AdminUserFields
{
    private const CAP_EDIT      = 'ims_manage_users';
    private const CAP_SENSITIVE = 'ims_view_salary';
    private const VOID_ACTION   = 'ims_void_compensation';
    private const VOID_NOTICE   = 'ims_comp';

    public static function init(): void
    {
        add_action('show_user_profile', [self::class, 'render']);
        add_action('edit_user_profile', [self::class, 'render']);

        add_action('user_profile_update_errors', [self::class, 'validate'], 10, 3);
        add_action('user_profile_update_errors', [self::class, 'add_not_saved_notice'], 99, 3);
        add_action('personal_options_update', [self::class, 'mark_for_save']);
        add_action('edit_user_profile_update', [self::class, 'mark_for_save']);
        add_action('profile_update', [self::class, 'save_if_marked'], 10, 1);

        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_' . self::VOID_ACTION, [self::class, 'handle_void']);
    }

    public static function enqueue(string $hook): void
    {
        if (!in_array($hook, ['user-edit.php', 'profile.php', 'user-new.php'], true)) {
            return;
        }
        wp_enqueue_style('ims-portal-tokens', IMS_PORTAL_URL . 'assets/css/ims-tokens.css', [], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-admin', IMS_PORTAL_URL . 'assets/css/admin.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
        wp_enqueue_script('ims-admin', IMS_PORTAL_URL . 'assets/js/admin.js', [], IMS_PORTAL_VERSION, true);
        wp_enqueue_style('ims-user-compensation', IMS_PORTAL_URL . 'assets/css/user-compensation.css', ['ims-admin'], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-user-account-log', IMS_PORTAL_URL . 'assets/css/user-account-log.css', ['ims-admin'], IMS_PORTAL_VERSION);
    }

    // ── 描画 ───────────────────────────────────────────────

    public static function render(\WP_User $user): void
    {
        if (!current_user_can(self::CAP_EDIT)) {
            return;
        }
        $uid = $user->ID;

        // ① 基本情報・ログイン設定
        $employee_code = get_user_meta($uid, 'employee_code', true);
        $auth_type     = get_user_meta($uid, 'auth_type', true) === 'google_sso' ? 'google_sso' : 'password';
        ?>
        <div class="ims-admin ims-user-cards">
            <div class="ims-user-card" data-auth="<?php echo esc_attr($auth_type); ?>">
                <h2>基本情報・ログイン設定</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="ims_employee_code">社員番号 <span class="ims-req">*</span></label></th>
                        <td><input type="text" id="ims_employee_code" name="ims_employee_code" class="regular-text"
                                   value="<?php echo esc_attr($employee_code); ?>">
                            <p class="description">一意の社員番号。他モジュールの突合キーになります。</p></td>
                    </tr>
                    <tr>
                        <th>ログイン方法</th>
                        <td>
                            <label><input type="radio" name="ims_auth_type" value="google_sso" class="ims-auth-radio"
                                <?php checked($auth_type, 'google_sso'); ?>> Google アカウント（<?php echo esc_html(GoogleDomain::label(GoogleOAuth::allowed_domain())); ?>）</label><br>
                            <label><input type="radio" name="ims_auth_type" value="password" class="ims-auth-radio"
                                <?php checked($auth_type, 'password'); ?>> ID・パスワード</label>
                            <p class="description ims-auth-hint">
                                Google アカウントを選んだ社員は WordPress パスワードを使用しません（下のパスワード欄は非表示になります）。
                            </p>
                        </td>
                    </tr>
                    <?php self::render_account_change_log_row($uid); ?>
                </table>
            </div>

            <?php self::render_org_card($uid); ?>
            <?php self::render_approver_card($user); ?>
            <?php if (current_user_can(self::CAP_SENSITIVE)) : ?>
                <?php self::render_sensitive_card($uid); ?>
            <?php endif; ?>
            <?php AdminRetiredPage::account_control_card($user); ?>
        </div>
        <?php
    }

    /**
     * ログイン情報（メールアドレス・ログイン方法）の変更履歴（修正管理表 A1）。履歴が無ければ何も出さない。新しい順。
     */
    private static function render_account_change_log_row(int $uid): void
    {
        $log = AccountChangeLogRepository::all($uid);
        if ($log === []) {
            return;
        }
        ?>
        <tr class="ims-account-log">
            <th>ログイン情報の変更履歴</th>
            <td>
                <details class="ims-history">
                    <summary>変更履歴（<?php echo count($log); ?>件）</summary>
                    <ul>
                        <?php foreach (array_reverse($log) as $entry) :
                            $operator = get_userdata((int) ($entry['by'] ?? 0));
                            ?>
                            <li>
                                <span class="ims-account-log-line"><?php echo esc_html(AccountChangeLog::describe($entry)); ?></span>
                                <span class="ims-account-log-meta"><?php echo esc_html(implode('・', [
                                    substr((string) ($entry['at'] ?? ''), 0, 16),
                                    $operator ? (string) $operator->display_name : '（不明）',
                                    (string) ($entry['source'] ?? ''),
                                ])); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
                <p class="description">社員CSVの取り込みでメールアドレスやログイン方法が変わったときの記録です。消すことはできません。</p>
            </td>
        </tr>
        <?php
    }

    private static function render_org_card(int $uid): void
    {
        $status = get_user_meta($uid, 'employment_status', true) ?: '在籍';
        $hours  = get_user_meta($uid, 'scheduled_work_hours', true);
        $hours  = $hours !== '' ? $hours : '8.00';
        ?>
        <div class="ims-user-card">
            <h2>所属情報</h2>
            <table class="form-table" role="presentation">
                <tr><th><label>所属</label></th><td><?php self::master_select('ims_affiliation_id', 'affiliation', (int) get_user_meta($uid, 'affiliation_id', true)); ?></td></tr>
                <tr><th><label>部署</label></th><td><?php self::master_select('ims_department_id', 'department', (int) get_user_meta($uid, 'department_id', true)); ?></td></tr>
                <tr><th><label>役職</label></th><td><?php self::master_select('ims_position_id', 'position', (int) get_user_meta($uid, 'position_id', true)); ?></td></tr>
                <tr><th><label>職種</label></th><td><?php self::master_select('ims_job_type_id', 'job_type', (int) get_user_meta($uid, 'job_type_id', true)); ?></td></tr>
                <tr><th><label>雇用形態</label></th><td><?php self::master_select('ims_employment_type_id', 'employment_type', (int) get_user_meta($uid, 'employment_type_id', true)); ?></td></tr>
                <tr>
                    <th><label for="ims_employment_status">在籍状況</label></th>
                    <td>
                        <select id="ims_employment_status" name="ims_employment_status">
                            <?php foreach (EmployeeRepository::EMPLOYMENT_STATUSES as $s) : ?>
                                <option value="<?php echo esc_attr($s); ?>" <?php selected($status, $s); ?>><?php echo esc_html($s); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">「退職」への変更後の無効化処理は退職者管理（実装予定）で行います。</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="ims_scheduled_work_hours">所定労働時間 / 日</label></th>
                    <td><input type="number" step="0.25" min="0" max="24" id="ims_scheduled_work_hours"
                               name="ims_scheduled_work_hours" value="<?php echo esc_attr($hours); ?>" class="small-text"> 時間</td>
                </tr>
                <?php self::render_employment_terms_rows($uid); ?>
                <?php self::render_default_business_row($uid); ?>
            </table>
        </div>
        <?php
    }

    /**
     * 入社日・退職日・週の所定労働日数・年間の所定労働日数（09 §3.2。有給の付与日数・付与日・消える日の計算に使う）。
     */
    private static function render_employment_terms_rows(int $uid): void
    {
        $v      = EmployeeRepository::employment_terms($uid);
        $notice = EmploymentTermsRule::missing_notice($v['hire_date'], $v['weekly_work_days'], $v['annual_work_days']);
        ?>
        <tr>
            <th><label for="ims_hire_date">入社日</label></th>
            <td><input type="date" id="ims_hire_date" name="ims_hire_date" value="<?php echo esc_attr($v['hire_date']); ?>">
                <p class="description">有給を付与する日と日数の計算に使います。</p>
                <?php if ($notice !== null) : ?>
                    <p class="description ims-terms-notice">⚠ <?php echo esc_html($notice); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th><label for="ims_weekly_work_days">週の所定労働日数</label></th>
            <td><input type="number" min="1" max="7" step="1" id="ims_weekly_work_days" name="ims_weekly_work_days"
                       value="<?php echo esc_attr($v['weekly_work_days']); ?>" class="small-text"> 日
                <p class="description">1週間に働く約束の日数です。週4日以下の人は、有給の日数が少なくなることがあります（比例付与）。</p></td>
        </tr>
        <tr>
            <th><label for="ims_annual_work_days">年間の所定労働日数</label></th>
            <td><input type="number" min="1" max="366" step="1" id="ims_annual_work_days" name="ims_annual_work_days"
                       value="<?php echo esc_attr($v['annual_work_days']); ?>" class="small-text"> 日
                <p class="description">週ごとの日数が決まっていない人だけ入れます。入れると、週の所定労働日数より優先します。</p></td>
        </tr>
        <tr>
            <th><label for="ims_retirement_date">退職日</label></th>
            <td><input type="date" id="ims_retirement_date" name="ims_retirement_date" value="<?php echo esc_attr($v['retirement_date']); ?>">
                <p class="description">実際に退職する日です。この日の翌日から、残っている有給は使えなくなります。
                    退職の手続き（在籍状況を「退職」にする）の前でも後でも入れられます。</p></td>
        </tr>
        <?php
    }

    /**
     * 画面の入社日などの入力を確かめる（EmploymentTermsRule）。
     *
     * @return array{values: array<string, string>, errors: array<int, string>}
     */
    private static function employment_terms_input(): array
    {
        $raw = [];
        foreach (array_keys(EmploymentTermsRule::LABELS) as $key) {
            $raw[$key] = sanitize_text_field(wp_unslash((string) ($_POST['ims_' . $key] ?? '')));
        }
        return EmploymentTermsRule::validate($raw);
    }

    private static function render_approver_card(\WP_User $user): void
    {
        $uid   = $user->ID;
        $first = (int) get_user_meta($uid, 'first_approver_id', true);
        $final = (int) get_user_meta($uid, 'final_approver_id', true);
        ?>
        <div class="ims-user-card">
            <h2>申請の承認者設定</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="ims_first_approver_id">確認者（第1承認者）</label></th>
                    <td><?php self::user_select('ims_first_approver_id', EmployeeRepository::first_approver_candidates(), $first, $uid); ?>
                        <p class="description">承認者（上長）以上の権限を持つ社員から選択します。本人は選べません。</p></td>
                </tr>
                <tr>
                    <th><label for="ims_final_approver_id">最終承認者（第2承認者）</label></th>
                    <td><?php self::user_select('ims_final_approver_id', EmployeeRepository::final_approver_candidates(), $final, $uid); ?>
                        <p class="description">人事管理担当者以上の権限を持つ社員から選択します。</p></td>
                </tr>
            </table>
        </div>
        <?php
    }

    private static function render_sensitive_card(int $uid): void
    {
        $today   = current_time('Y-m-d');
        $travel  = get_user_meta($uid, 'travel_unit_price', true);
        $commute = get_user_meta($uid, 'commute_one_way_km', true);
        $salary_rows = EmployeeRepository::salary_rows($uid);
        $notice  = isset($_GET[self::VOID_NOTICE]) ? sanitize_key(wp_unslash($_GET[self::VOID_NOTICE])) : '';
        ?>
        <div class="ims-user-card ims-card-sensitive ims-comp" id="ims-comp">
            <h2>給与・手当設定 <span class="ims-lock">🔒 人事・管理者のみ</span></h2>
            <?php if ($notice === 'voided') : ?>
                <div class="notice notice-success inline"><p>履歴を取り消しました。正しい内容は、変更の欄から登録し直してください。</p></div>
            <?php elseif ($notice === 'void_failed') : ?>
                <div class="notice notice-error inline"><p>履歴を取り消せませんでした（すでに取り消されている可能性があります）。</p></div>
            <?php endif; ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th>基本給</th>
                    <td>
                        <?php self::render_current_and_scheduled($salary_rows, $today, (int) get_user_meta($uid, 'base_salary', true)); ?>
                        <div class="ims-comp-change">
                            <label>新しい基本給 <input type="number" min="0" step="1" name="ims_base_salary" class="regular-text ims-comp-amount" value=""> 円</label>
                            <label>適用開始日 <input type="date" name="ims_base_salary_effective_date" value=""></label>
                            <label>備考 <input type="text" name="ims_base_salary_note" class="regular-text" placeholder="昇給・改定理由など（任意）"></label>
                        </div>
                        <p class="description">変えるときだけ、新しい金額と適用開始日の両方を入れて保存します。空欄のままなら今の金額は変わりません。</p>
                        <?php self::render_history($salary_rows, $today, 'salary', $uid, true); ?>
                    </td>
                </tr>
                <tr>
                    <th><label for="ims_travel_unit_price">交通費単価</label></th>
                    <td><input type="number" step="0.01" id="ims_travel_unit_price" name="ims_travel_unit_price"
                               value="<?php echo esc_attr($travel); ?>" class="small-text"> 円/km</td>
                </tr>
                <tr>
                    <th><label for="ims_commute_one_way_km">通勤片道距離</label></th>
                    <td><input type="number" step="0.01" id="ims_commute_one_way_km" name="ims_commute_one_way_km"
                               value="<?php echo esc_attr($commute); ?>" class="small-text"> km
                        <p class="description">直行直帰対応のため片道距離で管理します。</p></td>
                </tr>
                <tr>
                    <th><label for="ims_travel_condition_from">単価・距離を使い始める日</label></th>
                    <td><input type="date" id="ims_travel_condition_from" name="ims_travel_condition_from" value="">
                        <p class="description">
                            交通費単価か通勤片道距離を変えるときに入れます。この日以降の交通費を計算し直し、それより前の日は変えません（提出済み・確定済みの月も変わりません）。<br>
                            空欄のときは今日からになります。通勤片道距離を初めて登録するときに空欄にすると、提出前の日にもさかのぼって使います。
                        </p>
                        <?php self::render_travel_condition_history($uid); ?></td>
                </tr>
                <?php self::render_allowances_row($uid, $today); ?>
            </table>
        </div>
        <?php
    }

    /** 交通費単価・通勤片道距離の変更履歴（A12）。 */
    private static function render_travel_condition_history(int $uid): void
    {
        $rows = TravelConditionRepository::rows($uid);
        if ($rows === []) {
            return;
        }
        ?>
        <details>
            <summary>これまでの変更</summary>
            <table class="ims-comp-table widefat striped">
                <thead><tr><th>使い始める日</th><th>交通費単価</th><th>通勤片道距離</th><th>登録した日時</th><th>登録した人</th></tr></thead>
                <tbody>
                    <?php foreach ($rows as $r) :
                        $by = get_userdata((int) $r['created_by']);
                        ?>
                        <tr>
                            <td><?php echo esc_html((string) $r['apply_from'] === TravelConditionCalculator::BEGINNING ? 'はじめから' : (string) $r['apply_from']); ?></td>
                            <td><?php echo (float) $r['unit_price'] > 0 ? esc_html((string) $r['unit_price']) . ' 円/km' : '個別の単価なし'; ?></td>
                            <td><?php echo (float) $r['one_way_km'] > 0 ? esc_html((string) $r['one_way_km']) . ' km' : '未登録'; ?></td>
                            <td><?php echo esc_html((string) $r['created_at']); ?></td>
                            <td><?php echo esc_html($by ? (string) $by->display_name : '—'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <?php
    }

    private static function render_allowances_row(int $uid, string $today): void
    {
        $allowances = MasterRepository::all('allowance', false); // 有効な手当種類のみ
        if (empty($allowances)) {
            return;
        }
        ?>
        <tr>
            <th>手当設定</th>
            <td>
                <table class="ims-allowance-table ims-comp-table widefat striped">
                    <thead><tr><th class="ims-comp-col-name">手当</th><th>今の金額・予定・履歴</th><th class="ims-comp-col-input">新しい金額（円）</th><th class="ims-comp-col-input">適用開始日</th></tr></thead>
                    <tbody>
                        <?php foreach ($allowances as $a) :
                            $mid  = (int) $a['id'];
                            $rows = EmployeeRepository::allowance_rows($uid, $mid);
                            ?>
                            <tr>
                                <td><?php echo esc_html($a['allowance_name']); ?></td>
                                <td>
                                    <?php self::render_current_and_scheduled($rows, $today); ?>
                                    <?php self::render_history($rows, $today, 'allowance', $uid, false); ?>
                                </td>
                                <td><input type="number" min="0" step="1" name="ims_allowance_amount[<?php echo $mid; ?>]" value="" class="small-text ims-comp-amount"></td>
                                <td><input type="date" name="ims_allowance_date[<?php echo $mid; ?>]" value=""></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="description">変える手当だけ、新しい金額と適用開始日の両方を入れて保存します。空欄の手当は変わりません。</p>
            </td>
        </tr>
        <?php
    }

    /**
     * 今の金額（適用開始日つき）と、明日以降の予定を出す。
     * $legacy_amount：履歴が1件も無いときに出す金額（基本給の usermeta。手当は null）。
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private static function render_current_and_scheduled(array $rows, string $today, ?int $legacy_amount = null): void
    {
        $current = CompensationHistoryCalculator::current($rows, $today);
        echo '<div class="ims-comp-current">';
        if ($current !== null) {
            echo '<strong>' . esc_html(number_format((int) $current['amount'])) . ' 円</strong>'
                . '<span class="ims-comp-date">（' . esc_html(self::date_label((string) $current['effective_date'])) . 'から）</span>';
        } elseif ($rows === [] && $legacy_amount !== null && $legacy_amount > 0) {
            // 履歴を持つ前に登録された基本給（usermeta だけにある値）
            echo '<strong>' . esc_html(number_format($legacy_amount)) . ' 円</strong>'
                . '<span class="ims-comp-date">（適用開始日の記録なし）</span>';
        } else {
            echo '<span class="ims-comp-none">未登録</span>';
        }
        echo '</div>';
        foreach (CompensationHistoryCalculator::scheduled($rows, $today) as $row) {
            echo '<div class="ims-comp-scheduled">予定：' . esc_html(self::date_label((string) $row['effective_date'])) . 'から '
                . esc_html(number_format((int) $row['amount'])) . ' 円</div>';
        }
    }

    /**
     * 変更履歴（取り消した行も含む）。取り消していない行には「取り消す」を付ける。
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private static function render_history(array $rows, string $today, string $kind, int $uid, bool $with_note): void
    {
        if ($rows === []) {
            return;
        }
        $current    = CompensationHistoryCalculator::current($rows, $today);
        $current_id = $current !== null ? (int) $current['id'] : 0;
        ?>
        <details class="ims-history ims-comp-history">
            <summary>変更履歴（<?php echo count($rows); ?>件）</summary>
            <ul>
                <?php foreach (CompensationHistoryCalculator::history($rows) as $row) :
                    $id     = (int) $row['id'];
                    $voided = !empty($row['voided_at']);
                    $label  = $voided ? '取り消し済み'
                        : ($id === $current_id ? '今の金額' : ((string) $row['effective_date'] > $today ? '予定' : '過去'));
                    ?>
                    <li class="<?php echo $voided ? 'is-voided' : ''; ?>">
                        <span class="ims-comp-tag"><?php echo esc_html($label); ?></span>
                        <span class="ims-comp-line"><?php echo esc_html(self::date_label((string) $row['effective_date'])); ?>から
                            <?php echo esc_html(number_format((int) $row['amount'])); ?> 円
                            <?php if ($with_note && !empty($row['note'])) : ?>（<?php echo esc_html((string) $row['note']); ?>）<?php endif; ?>
                        </span>
                        <?php if ($voided) : ?>
                            <span class="ims-comp-meta">取り消し <?php echo esc_html(substr((string) $row['voided_at'], 0, 16)); ?></span>
                        <?php endif; ?>
                        <?php if (!$voided) : ?>
                            <a class="ims-comp-void" href="<?php echo esc_url(self::void_url($kind, $id, $uid)); ?>"
                               onclick="return confirm('この履歴を取り消します。よろしいですか？\n取り消した履歴は給与の計算に使われなくなります（記録は残ります）。');">取り消す</a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
        <?php
    }

    private static function date_label(string $date): string
    {
        $ts = strtotime($date);
        return $ts === false ? $date : date('Y年n月j日', $ts);
    }

    private static function void_url(string $kind, int $id, int $uid): string
    {
        return wp_nonce_url(
            add_query_arg(
                ['action' => self::VOID_ACTION, 'kind' => $kind, 'id' => $id, 'user_id' => $uid],
                admin_url('admin-post.php')
            ),
            self::VOID_ACTION . '_' . $kind . '_' . $id
        );
    }

    /**
     * 基本給・手当の履歴を取り消す（5v-2。admin-post。行は消さずに取り消しの印を付ける：01 §3.4）。
     */
    public static function handle_void(): void
    {
        $kind = isset($_GET['kind']) ? sanitize_key(wp_unslash($_GET['kind'])) : '';
        $id   = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        $uid  = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;

        if (!current_user_can(self::CAP_EDIT) || !current_user_can(self::CAP_SENSITIVE) || !current_user_can('edit_user', $uid)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
        check_admin_referer(self::VOID_ACTION . '_' . $kind . '_' . $id);

        $ok = false;
        if ($kind === 'salary') {
            $ok = EmployeeRepository::void_salary_history($uid, $id, get_current_user_id());
        } elseif ($kind === 'allowance') {
            $ok = EmployeeRepository::void_allowance($uid, $id, get_current_user_id());
        }

        $url = add_query_arg([self::VOID_NOTICE => $ok ? 'voided' : 'void_failed'], get_edit_user_link($uid));
        wp_safe_redirect($url . '#ims-comp');
        exit;
    }

    // ── 検証 ───────────────────────────────────────────────

    /**
     * @param \WP_Error $errors
     */
    public static function validate($errors, bool $update, $user): void
    {
        if (!current_user_can(self::CAP_EDIT) || !isset($user->ID)) {
            return;
        }
        $uid = (int) $user->ID;

        // 社員番号の一意性
        $code = sanitize_text_field(wp_unslash($_POST['ims_employee_code'] ?? ''));
        if ($code !== '' && EmployeeRepository::employee_code_exists($code, $uid)) {
            $errors->add('ims_employee_code', '<strong>エラー</strong>：その社員番号は既に使用されています。');
        }

        // 自分自身・最後のシステム管理者は退職にできない（A8）。エラーがあれば何も保存されない（A7）
        $new_status = sanitize_text_field(wp_unslash($_POST['ims_employment_status'] ?? ''));
        if ($new_status === '退職' && !EmployeeRepository::is_retired($uid)) {
            $reason = EmployeeRepository::retirement_block_reason($uid, get_current_user_id());
            if ($reason !== null) {
                $errors->add('ims_employment_status', '<strong>エラー</strong>：' . esc_html($reason));
            }
        }

        // Google SSO のドメイン制限
        $auth = ($_POST['ims_auth_type'] ?? 'password') === 'google_sso' ? 'google_sso' : 'password';
        $email = sanitize_email(wp_unslash($_POST['email'] ?? $user->user_email ?? ''));
        $domain = GoogleOAuth::allowed_domain();
        if ($auth === 'google_sso' && $email !== '' && !GoogleDomain::matches($email, $domain)) {
            $errors->add('ims_auth_type', '<strong>エラー</strong>：Google アカウント認証には ' . esc_html(GoogleDomain::label($domain)) . ' のメールアドレスが必要です。');
        }

        // 入社日・退職日・週の所定労働日数・年間の所定労働日数（09 §3.2）
        if (isset($_POST['ims_hire_date'])) {
            foreach (self::employment_terms_input()['errors'] as $message) {
                $errors->add('ims_employment_terms', '<strong>エラー</strong>：' . esc_html($message));
            }
        }

        // 承認者の自己参照・権限レベル
        $first = (int) ($_POST['ims_first_approver_id'] ?? 0);
        $final = (int) ($_POST['ims_final_approver_id'] ?? 0);
        if ($first === $uid && $first !== 0) {
            $errors->add('ims_first_approver_id', '<strong>エラー</strong>：確認者に本人は設定できません。');
        }
        if ($final === $uid && $final !== 0) {
            $errors->add('ims_final_approver_id', '<strong>エラー</strong>：最終承認者に本人は設定できません。');
        }
        if ($first > 0) {
            $u = get_userdata($first);
            if (!$u || !$u->has_cap('ims_approve')) {
                $errors->add('ims_first_approver_id', '<strong>エラー</strong>：確認者は承認者以上の権限が必要です。');
            }
        }
        if ($final > 0) {
            $u = get_userdata($final);
            if (!$u || !$u->has_cap('ims_manage_users')) {
                $errors->add('ims_final_approver_id', '<strong>エラー</strong>：最終承認者は人事管理担当者以上の権限が必要です。');
            }
        }

        // 基本給・手当の変更（5v-2）：金額と適用開始日の両方が要る。正しくない入力は保存されない
        // （EmployeeRepository::save_sensitive が同じ判定で飛ばす）ので、ここで理由を出す。
        if (current_user_can(self::CAP_SENSITIVE)) {
            $from = sanitize_text_field(wp_unslash((string) ($_POST['ims_travel_condition_from'] ?? '')));
            if ($from !== '' && !CompensationHistoryCalculator::is_valid_date($from)) {
                $errors->add('ims_travel_condition_from', '<strong>エラー</strong>：単価・距離を使い始める日の形が正しくありません。');
            }
            foreach (self::compensation_errors() as $message) {
                $errors->add('ims_compensation', '<strong>エラー</strong>：' . esc_html($message));
            }
        }
    }

    /**
     * エラーがあるときは、画面のどの項目も保存していないことを最後に一言添える（A7）。
     *
     * @param \WP_Error $errors
     */
    public static function add_not_saved_notice($errors, bool $update, $user): void
    {
        if (!$update || !current_user_can(self::CAP_EDIT) || !$errors->has_errors()) {
            return;
        }
        $errors->add(
            'ims_not_saved',
            'エラーがあるため、この画面の変更はどれも保存していません。上の内容を直してから、もう一度「ユーザーを更新」を押してください。'
        );
    }

    /**
     * 基本給・手当の変更欄の入力エラー（CompensationHistoryCalculator::validate_change と同じ判定）。
     *
     * @return array<int, string>
     */
    private static function compensation_errors(): array
    {
        $messages = [];
        $salary = CompensationHistoryCalculator::validate_change(
            sanitize_text_field(wp_unslash((string) ($_POST['ims_base_salary'] ?? ''))),
            sanitize_text_field(wp_unslash((string) ($_POST['ims_base_salary_effective_date'] ?? ''))),
            '基本給'
        );
        if ($salary['error'] !== null) {
            $messages[] = $salary['error'];
        }

        $amounts = isset($_POST['ims_allowance_amount']) && is_array($_POST['ims_allowance_amount']) ? wp_unslash($_POST['ims_allowance_amount']) : [];
        $dates   = isset($_POST['ims_allowance_date']) && is_array($_POST['ims_allowance_date']) ? wp_unslash($_POST['ims_allowance_date']) : [];
        if ($amounts !== []) {
            $names = [];
            foreach (MasterRepository::all('allowance', true) as $a) {
                $names[(int) $a['id']] = (string) $a['allowance_name'];
            }
            foreach ($amounts as $mid => $amount) {
                $check = CompensationHistoryCalculator::validate_change(
                    is_scalar($amount) ? sanitize_text_field((string) $amount) : '',
                    is_scalar($dates[$mid] ?? null) ? sanitize_text_field((string) $dates[$mid]) : '',
                    $names[(int) $mid] ?? '手当'
                );
                if ($check['error'] !== null) {
                    $messages[] = $check['error'];
                }
            }
        }
        return $messages;
    }

    /**
     * デフォルト事業（01 §3.3① default_business_id）。設定すると、退勤打刻のときにその日の事業別時間を
     * この事業で自動記録する（03 §3.3）。事業マスタは 03（勤怠）モジュールのもの。
     */
    private static function render_default_business_row(int $uid): void
    {
        if (!class_exists(\IMS\Module\Attendance\BusinessRepository::class)) {
            return;
        }
        $current = (int) get_user_meta($uid, 'default_business_id', true);
        ?>
        <tr>
            <th><label for="ims_default_business_id">デフォルト事業</label></th>
            <td>
                <select id="ims_default_business_id" name="ims_default_business_id">
                    <option value="0">設定しない（毎日手で入力する）</option>
                    <?php foreach (\IMS\Module\Attendance\BusinessRepository::all(false) as $b) : ?>
                        <option value="<?php echo (int) $b['business_id']; ?>" <?php selected($current, (int) $b['business_id']); ?>>
                            <?php echo esc_html((string) $b['business_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="description">
                    設定すると、退勤の打刻をしたときに、その日の事業別時間をこの事業で自動的に記録します（休憩の時間は除きます）。
                    ほかの事業でも働いた日は、本人が月次勤怠表で直せます。
                </p>
            </td>
        </tr>
        <?php
    }

    // ── 保存 ───────────────────────────────────────────────

    /** 保存の印だけ付ける。実際の保存はエラーが無いとき（profile_update）に行う（A7）。 */
    public static function mark_for_save(int $user_id): void
    {
        if (current_user_can(self::CAP_EDIT)) {
            DeferredProfileSave::mark($user_id);
        }
    }

    /** 社員編集画面の保存で、エラーが無く WordPress がユーザーを更新した後にだけ保存する（A7）。 */
    public static function save_if_marked(int $user_id): void
    {
        if (DeferredProfileSave::take($user_id)) {
            self::save($user_id);
        }
    }

    private static function save(int $user_id): void
    {
        if (!current_user_can(self::CAP_EDIT)) {
            return;
        }

        $prev_status = get_user_meta($user_id, 'employment_status', true);
        $new_status  = sanitize_text_field(wp_unslash($_POST['ims_employment_status'] ?? '在籍'));

        EmployeeRepository::save_basic_and_org($user_id, [
            'employee_code'        => sanitize_text_field(wp_unslash($_POST['ims_employee_code'] ?? '')),
            'auth_type'            => $_POST['ims_auth_type'] ?? 'password',
            'affiliation_id'       => $_POST['ims_affiliation_id'] ?? 0,
            'department_id'        => $_POST['ims_department_id'] ?? 0,
            'position_id'          => $_POST['ims_position_id'] ?? 0,
            'job_type_id'          => $_POST['ims_job_type_id'] ?? 0,
            'employment_type_id'   => $_POST['ims_employment_type_id'] ?? 0,
            'employment_status'    => $new_status,
            'scheduled_work_hours' => $_POST['ims_scheduled_work_hours'] ?? 8.0,
        ]);

        // 在籍状況の遷移に伴う副作用（退職ボタン以外の経路でも確実に走らせる）
        // （判定と処理は社員CSVと共通。A10）
        EmployeeRepository::apply_status_transition($user_id, (string) $prev_status, $new_status, get_current_user_id());

        self::save_default_business($user_id, (int) ($_POST['ims_default_business_id'] ?? 0));
        self::save_employment_terms($user_id);

        EmployeeRepository::save_approvers($user_id, [
            'first_approver_id' => $_POST['ims_first_approver_id'] ?? 0,
            'final_approver_id' => $_POST['ims_final_approver_id'] ?? 0,
        ]);

        // 給与・手当は ims_view_salary 保有者のみ保存（権限のないユーザーの画面には
        // そもそもフィールドが出ないが、二重に防御する）
        if (current_user_can(self::CAP_SENSITIVE)) {
            EmployeeRepository::save_sensitive($user_id, [
                'base_salary'                 => sanitize_text_field(wp_unslash((string) ($_POST['ims_base_salary'] ?? ''))),
                'base_salary_effective_date'  => sanitize_text_field(wp_unslash($_POST['ims_base_salary_effective_date'] ?? '')),
                'base_salary_note'            => sanitize_text_field(wp_unslash($_POST['ims_base_salary_note'] ?? '')),
                'travel_unit_price'           => $_POST['ims_travel_unit_price'] ?? 0,
                'commute_one_way_km'          => $_POST['ims_commute_one_way_km'] ?? 0,
                'travel_condition_from'       => sanitize_text_field(wp_unslash((string) ($_POST['ims_travel_condition_from'] ?? ''))),
                'allowance_amount'            => isset($_POST['ims_allowance_amount']) && is_array($_POST['ims_allowance_amount']) ? wp_unslash($_POST['ims_allowance_amount']) : [],
                'allowance_date'              => isset($_POST['ims_allowance_date']) && is_array($_POST['ims_allowance_date']) ? wp_unslash($_POST['ims_allowance_date']) : [],
            ], get_current_user_id());
        }
    }

    /** 入社日などを保存する。空欄は未登録にする。正しくない入力は保存しない（validate でエラーを出している）。 */
    private static function save_employment_terms(int $user_id): void
    {
        if (!isset($_POST['ims_hire_date'])) {
            return; // 欄が出ていない画面からの保存では触らない
        }
        $checked = self::employment_terms_input();
        if ($checked['errors'] !== []) {
            return;
        }
        EmployeeRepository::save_employment_terms($user_id, $checked['values'], true);
    }

    /** デフォルト事業を保存する。0・存在しない・無効な事業なら「設定しない」にする。 */
    private static function save_default_business(int $user_id, int $business_id): void
    {
        if (!isset($_POST['ims_default_business_id']) || !class_exists(\IMS\Module\Attendance\BusinessRepository::class)) {
            return; // 欄が出ていない画面からの保存では触らない
        }
        $business = $business_id > 0 ? \IMS\Module\Attendance\BusinessRepository::find($business_id) : null;
        if ($business !== null && (int) $business['is_active'] === 1) {
            update_user_meta($user_id, 'default_business_id', $business_id);
            return;
        }
        delete_user_meta($user_id, 'default_business_id');
    }

    // ── 部品 ───────────────────────────────────────────────

    private static function master_select(string $name, string $type, int $selected): void
    {
        $rows = MasterRepository::all($type, false); // 有効項目のみ
        // 選択中の項目が停止済みでも、現状値は選択肢に残す
        $selected_row = $selected > 0 ? MasterRepository::find($type, $selected) : null;
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        if ($selected_row && !in_array($selected, $ids, true)) {
            $rows[] = $selected_row;
        }
        $name_col = MasterRepository::config($type)['name_col'];
        echo '<select name="' . esc_attr($name) . '"><option value="0">（未指定）</option>';
        foreach ($rows as $r) {
            printf(
                '<option value="%d" %s>%s</option>',
                (int) $r['id'],
                selected($selected, (int) $r['id'], false),
                esc_html($r[$name_col] ?? '')
            );
        }
        echo '</select>';
    }

    /**
     * @param array<int, \WP_User> $candidates
     */
    private static function user_select(string $name, array $candidates, int $selected, int $exclude_id): void
    {
        echo '<select name="' . esc_attr($name) . '"><option value="0">（未設定）</option>';
        foreach ($candidates as $u) {
            if ($u->ID === $exclude_id) {
                continue; // 本人は候補から除外
            }
            $code = get_user_meta($u->ID, 'employee_code', true);
            $label = $u->display_name . ($code ? " ({$code})" : '');
            printf(
                '<option value="%d" %s>%s</option>',
                $u->ID,
                selected($selected, $u->ID, false),
                esc_html($label)
            );
        }
        echo '</select>';
    }
}
