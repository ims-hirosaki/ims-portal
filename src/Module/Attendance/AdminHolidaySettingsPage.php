<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Module\User\EmployeeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 「勤怠管理 > 休日の設定」画面（03 §2.4。Phase 5j-1。ユーザー確認済み）。
 *
 * ・会社全体：法定休日の曜日（1つ）と、所定休日の曜日（会社の標準）
 * ・社員ごと：所定休日の曜日（会社の標準どおり／個別に設定）
 * 権限：ims_manage_masters（人事管理担当者以上）。
 */
final class AdminHolidaySettingsPage
{
    public const MENU_SLUG      = 'ims-holiday-settings';
    private const CAP           = 'ims_manage_masters';
    private const NONCE_COMPANY = 'ims_save_holiday_company';
    private const NONCE_USERS   = 'ims_save_holiday_users';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 12);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_ims_save_holiday_company', [self::class, 'handle_save_company']);
        add_action('admin_post_ims_save_holiday_users', [self::class, 'handle_save_users']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            AdminMenu::ATTENDANCE_PARENT, // 「勤怠管理」
            '休日の設定',
            '休日の設定',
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
        wp_enqueue_style('ims-holiday-settings', IMS_PORTAL_URL . 'assets/css/holiday-settings.css', ['ims-admin'], IMS_PORTAL_VERSION);
    }

    public static function handle_save_company(): void
    {
        self::guard();
        check_admin_referer(self::NONCE_COMPANY);

        $legal = HolidayCalendar::normalize_weekday(sanitize_text_field(wp_unslash($_POST['legal_weekday'] ?? '')));
        $days  = self::posted_weekdays($_POST['scheduled_weekdays'] ?? []);
        HolidaySettings::save_company($legal, $days);

        self::redirect('saved_company');
    }

    public static function handle_save_users(): void
    {
        self::guard();
        check_admin_referer(self::NONCE_USERS);

        $posted = is_array($_POST['users'] ?? null) ? wp_unslash($_POST['users']) : [];
        foreach (EmployeeRepository::list_employees() as $user) {
            $row = $posted[$user->ID] ?? null;
            if (!is_array($row)) {
                continue; // 画面に出ていなかった社員は変更しない
            }
            if (($row['mode'] ?? 'standard') === 'custom') {
                HolidaySettings::save_user((int) $user->ID, self::posted_weekdays($row['days'] ?? []));
            } else {
                HolidaySettings::save_user((int) $user->ID, null);
            }
        }

        self::redirect('saved_users');
    }

    public static function render(): void
    {
        self::guard();

        $legal     = HolidaySettings::legal_weekday();
        $company   = HolidaySettings::company_scheduled_weekdays();
        $employees = EmployeeRepository::list_employees();
        $notice    = sanitize_key($_GET['ims_notice'] ?? '');
        $labels    = HolidayCalendar::WEEKDAY_LABELS;
        ?>
        <div class="wrap ims-admin ims-holiday-settings">
            <h1>休日の設定</h1>

            <?php if ($notice === 'saved_company') : ?>
                <div class="notice notice-success is-dismissible"><p>会社全体の休日を保存しました。</p></div>
            <?php elseif ($notice === 'saved_users') : ?>
                <div class="notice notice-success is-dismissible"><p>社員ごとの所定休日を保存しました。</p></div>
            <?php endif; ?>

            <p class="ims-note">
                その日が「出勤日」「所定休日」「法定休日」のどれにあたるかを決める設定です。<br>
                法定休日には有給休暇を申請できません。所定休日には有給休暇を申請できます。
            </p>

            <section class="ims-hs-section">
                <h2>会社全体の休日</h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field(self::NONCE_COMPANY); ?>
                    <input type="hidden" name="action" value="ims_save_holiday_company">

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="legal_weekday">法定休日の曜日</label></th>
                            <td>
                                <select name="legal_weekday" id="legal_weekday">
                                    <option value="" <?php selected($legal, null); ?>>設定しない</option>
                                    <?php foreach ($labels as $w => $label) : ?>
                                        <option value="<?php echo (int) $w; ?>" <?php selected($legal, $w); ?>><?php echo esc_html($label); ?>曜日</option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">会社全体で1つの曜日です。全社員に同じ曜日が使われます。</p>
                                <?php if ($legal === null) : ?>
                                    <p class="ims-hs-warning">まだ設定されていません。設定するまでは、どの日も法定休日として扱いません。</p>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">所定休日の曜日<br><span class="ims-hs-sub">（会社の標準）</span></th>
                            <td>
                                <fieldset class="ims-hs-days">
                                    <legend class="screen-reader-text">所定休日の曜日（会社の標準）</legend>
                                    <?php foreach ($labels as $w => $label) : ?>
                                        <label class="ims-hs-day">
                                            <input type="checkbox" name="scheduled_weekdays[]" value="<?php echo (int) $w; ?>" <?php checked(in_array($w, $company, true)); ?>>
                                            <?php echo esc_html($label); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </fieldset>
                                <p class="description">複数選べます。法定休日と同じ曜日を選んだ場合は、法定休日として扱います。</p>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button('会社全体の休日を保存する'); ?>
                </form>
            </section>

            <section class="ims-hs-section">
                <h2>社員ごとの所定休日</h2>
                <p class="ims-note">
                    休みの曜日が会社の標準と違う社員だけ「個別に設定」を選んでください。<br>
                    法定休日（<?php echo esc_html($legal === null ? '設定なし' : $labels[$legal] . '曜日'); ?>）は会社全体で共通のため、ここでは変えられません。
                </p>

                <?php if ($employees === []) : ?>
                    <p>社員が登録されていません。</p>
                <?php else : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field(self::NONCE_USERS); ?>
                    <input type="hidden" name="action" value="ims_save_holiday_users">

                    <table class="widefat striped ims-hs-users">
                        <thead>
                            <tr>
                                <th scope="col">社員</th>
                                <th scope="col">設定のしかた</th>
                                <th scope="col">所定休日の曜日</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($employees as $user) :
                            $uid      = (int) $user->ID;
                            $override = HolidaySettings::user_override($uid);
                            $custom   = $override !== null;
                            $days     = $override ?? $company;
                            $base     = 'users[' . $uid . ']';
                            ?>
                            <tr>
                                <td><?php echo esc_html($user->display_name); ?></td>
                                <td class="ims-hs-mode">
                                    <label><input type="radio" name="<?php echo esc_attr($base . '[mode]'); ?>" value="standard" <?php checked(!$custom); ?>> 会社の標準どおり</label>
                                    <label><input type="radio" name="<?php echo esc_attr($base . '[mode]'); ?>" value="custom" <?php checked($custom); ?>> 個別に設定</label>
                                </td>
                                <td>
                                    <div class="ims-hs-days">
                                        <?php foreach ($labels as $w => $label) :
                                            $is_legal = ($legal === $w);
                                            ?>
                                            <label class="ims-hs-day<?php echo $is_legal ? ' is-legal' : ''; ?>">
                                                <input type="checkbox" name="<?php echo esc_attr($base . '[days][]'); ?>" value="<?php echo (int) $w; ?>"
                                                    <?php checked(!$is_legal && in_array($w, $days, true)); ?> <?php disabled($is_legal); ?>>
                                                <?php echo esc_html($label); ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>

                    <?php submit_button('社員ごとの所定休日を保存する'); ?>
                </form>
                <?php endif; ?>
            </section>
        </div>
        <?php
    }

    /** @return array<int, int> */
    private static function posted_weekdays(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }
        return HolidayCalendar::normalize_weekdays(array_map('strval', array_values($values)), null);
    }

    private static function redirect(string $notice): void
    {
        wp_safe_redirect(add_query_arg(['ims_notice' => $notice], admin_url('admin.php?page=' . self::MENU_SLUG)));
        exit;
    }

    private static function guard(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }
}
