<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 「有給管理 > 設定」画面（09 §3.1）。
 *
 * 付与日の決め方（入社日ごと／全員そろえる）・そろえる日・年5日のお知らせを出す時期・管理を始めた日を保存する。
 * 保存するだけで、すでに付与した記録は変えない（次の付与から使う）。
 * 権限：ims_manage_users（hr_admin・administrator。09 §5.2）。
 *
 * 有給管理のメニューは今はこの画面だけなので、トップレベルのメニューをこの画面のスラッグで作る。
 * 有給の一覧（09 §5.2）を足すときに、トップをその一覧にし、この画面はサブメニューにする（URL は変わらない）。
 */
final class AdminSettingsPage
{
    public const MENU_SLUG = 'ims-paid-leave-settings';
    private const CAP      = 'ims_manage_users';
    private const ACTION   = 'ims_save_paid_leave_settings';
    private const ERRORS   = 'ims_paid_leave_settings_errors_';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 10);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle_save']);
    }

    public static function register_menu(): void
    {
        // 親メニュー「有給管理」は有給の一覧（AdminListPage。5z-5）。URL（page=ims-paid-leave-settings）は変えない。
        add_submenu_page(AdminListPage::MENU_SLUG, '有給の設定', '設定', self::CAP, self::MENU_SLUG, [self::class, 'render']);
    }

    public static function enqueue(string $hook): void
    {
        if (!str_contains($hook, self::MENU_SLUG)) {
            return;
        }
        wp_enqueue_style('ims-portal-tokens', IMS_PORTAL_URL . 'assets/css/ims-tokens.css', [], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-admin', IMS_PORTAL_URL . 'assets/css/admin.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-paid-leave-settings', IMS_PORTAL_URL . 'assets/css/paid-leave-settings.css', ['ims-admin'], IMS_PORTAL_VERSION);
    }

    public static function handle_save(): void
    {
        self::guard();
        check_admin_referer(self::ACTION);

        $input = [];
        foreach (['grant_mode', 'uniform_month', 'uniform_day', 'notice_after_months', 'start_date'] as $key) {
            $input[$key] = sanitize_text_field(wp_unslash((string) ($_POST[$key] ?? '')));
        }
        // 付与の記録があるときは、管理を始めた日を変えさせない（5z-6。09 §3.1）
        $current = (string) PaidLeaveSettings::get()['start_date'];
        $checked = PaidLeaveSettings::validate($input);
        $guard   = $checked['errors'] === [] ? GrantEditRule::start_date_change_error($current, (string) $checked['values']['start_date'], GrantRepository::count_active()) : null;
        $errors  = $guard !== null ? [$guard] : PaidLeaveSettings::save($input);
        if ($errors !== []) {
            set_transient(self::ERRORS . get_current_user_id(), ['errors' => $errors, 'input' => $input], 300);
        }

        wp_safe_redirect(add_query_arg(['ims_notice' => $errors === [] ? 'saved' : 'invalid'], admin_url('admin.php?page=' . self::MENU_SLUG)));
        exit;
    }

    public static function render(): void
    {
        self::guard();

        $v      = PaidLeaveSettings::get();
        $notice = sanitize_key($_GET['ims_notice'] ?? '');
        $failed = null;
        if ($notice === 'invalid') {
            $failed = get_transient(self::ERRORS . get_current_user_id());
            delete_transient(self::ERRORS . get_current_user_id());
            if (is_array($failed) && is_array($failed['input'] ?? null)) {
                $v = array_merge($v, $failed['input']); // 入れ直さなくて済むよう、送った値を出す
            }
        }
        ?>
        <div class="wrap ims-admin ims-pl-settings">
            <h1>有給の設定</h1>

            <?php if ($notice === 'saved') : ?>
                <div class="notice notice-success is-dismissible"><p>設定を保存しました。</p></div>
            <?php elseif ($notice === 'invalid') : ?>
                <div class="notice notice-error"><p>入力に誤りがあるため、保存していません。</p>
                    <?php if (is_array($failed) && !empty($failed['errors'])) : ?>
                        <ul><?php foreach ((array) $failed['errors'] as $e) : ?><li><?php echo esc_html((string) $e); ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <p class="ims-note">
                会社全体の有給の決まりを設定します。設定を変えても、すでに付与した有給は変わりません。次の付与から使われます。
            </p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::ACTION); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">付与日の決め方</th>
                        <td>
                            <label class="ims-pl-choice">
                                <input type="radio" name="grant_mode" value="<?php echo esc_attr(PaidLeaveSettings::MODE_UNIFORM); ?>" <?php checked((string) $v['grant_mode'], PaidLeaveSettings::MODE_UNIFORM); ?>>
                                <strong>全員そろえる</strong>
                                <span class="ims-pl-desc">毎年決まった日（下の「そろえる日」）に全員へ付与します。
                                    途中で入社した人は、初回だけ入社6か月後に付与し、その後に来る最初のそろえる日に2回目を付与します（1年待たずに前倒し）。
                                    例：7月1日入社 → 初回 翌年1月1日（10日）→ 2回目 翌年のそろえる日（11日）→ 以後毎年そろえる日。</span>
                            </label>
                            <label class="ims-pl-choice">
                                <input type="radio" name="grant_mode" value="<?php echo esc_attr(PaidLeaveSettings::MODE_HIRE_DATE); ?>" <?php checked((string) $v['grant_mode'], PaidLeaveSettings::MODE_HIRE_DATE); ?>>
                                <strong>入社日ごと</strong>
                                <span class="ims-pl-desc">入社6か月後に初回を付与し、その後は1年ごとに付与します。人によって付与日が違います。</span>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ims_pl_uniform_month">そろえる日</label></th>
                        <td>
                            <select id="ims_pl_uniform_month" name="uniform_month">
                                <?php for ($m = 1; $m <= 12; $m++) : ?>
                                    <option value="<?php echo $m; ?>" <?php selected((int) $v['uniform_month'], $m); ?>><?php echo $m; ?>月</option>
                                <?php endfor; ?>
                            </select>
                            <select name="uniform_day" aria-label="日">
                                <?php for ($d = 1; $d <= 31; $d++) : ?>
                                    <option value="<?php echo $d; ?>" <?php selected((int) $v['uniform_day'], $d); ?>><?php echo $d; ?>日</option>
                                <?php endfor; ?>
                            </select>
                            <p class="description">「全員そろえる」のときに使います。年度の始まり（4月1日）にそろえる会社が多いです。2月29日は選べません。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ims_pl_notice">年5日のお知らせ</label></th>
                        <td>
                            付与日から
                            <select id="ims_pl_notice" name="notice_after_months">
                                <?php for ($m = 1; $m <= 11; $m++) : ?>
                                    <option value="<?php echo $m; ?>" <?php selected((int) $v['notice_after_months'], $m); ?>><?php echo $m; ?>か月後</option>
                                <?php endfor; ?>
                            </select>
                            に、まだ5日取っていない人へお知らせを出す
                            <p class="description">10日以上付与された人は、付与日から1年以内に5日取る決まりがあります（法律）。
                                この時期を過ぎても届いていない人に、本人のポータルと有給の一覧でお知らせします。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ims_pl_start">管理を始めた日</label></th>
                        <td>
                            <input type="date" id="ims_pl_start" name="start_date" value="<?php echo esc_attr((string) $v['start_date']); ?>">
                            <p class="description">ポータルで有給の残日数を管理し始めた日です。今の残日数を取り込むときに、その時点の日付を入れます。
                                この日より前に取った有給は、残日数の計算に数えません（取り込んだ残日数に含まれているため）。</p>
                            <?php if ((string) $v['start_date'] !== '' && GrantRepository::count_active() > 0) : ?>
                                <p class="description ims-pl-locked">付与の記録があるため、この日は変えられません（変えると残日数がずれるため）。</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>

                <?php submit_button('保存する'); ?>
            </form>
        </div>
        <?php
    }

    private static function guard(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }
}
