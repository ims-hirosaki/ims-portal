<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

use IMS\Module\User\Auth\AdminAuthSettingsPage;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 「ポータル設定 > 在宅ワーク手当」画面（03 §2.5。00 §4.4）。全社共通の日額と、その変更履歴。
 * 権限：ims_manage_masters（hr_admin・administrator）。金額の設定なので、ガソリン単価の変更と同じ権限レベル。
 */
final class AdminRemoteAllowancePage
{
    private const MENU_SLUG = 'ims-remote-allowance';
    private const CAP       = 'ims_manage_masters';
    private const NONCE     = 'ims_save_remote_allowance';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 12);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_ims_save_remote_allowance', [self::class, 'handle_save']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            AdminAuthSettingsPage::PARENT_SLUG, // 「ポータル設定」
            '在宅ワーク手当',
            '在宅ワーク手当',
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
    }

    public static function handle_save(): void
    {
        self::guard();
        check_admin_referer(self::NONCE);

        $input = static fn(string $key): string => sanitize_text_field(wp_unslash((string) ($_POST[$key] ?? '')));
        $full  = RemoteAllowanceCalculator::parse_amount($input('full_amount'));
        $half  = RemoteAllowanceCalculator::parse_amount($input('half_amount'));
        $month = RemoteAllowanceCalculator::parse_month($input('apply_from'));

        if ($full === null || $half === null) {
            self::redirect('amount');
        }
        if ($month === null) {
            self::redirect('month');
        }
        self::redirect(RemoteAllowanceRepository::add($full, $half, $month, get_current_user_id()) ? 'saved' : 'failed');
    }

    public static function render(): void
    {
        self::guard();

        $history  = RemoteAllowanceRepository::history();
        $month    = SalaryCycleSettings::year_month_for_date(current_time('Y-m-d'));
        $current  = RemoteAllowanceCalculator::rates_for_month($history, $month);
        $upcoming = RemoteAllowanceCalculator::upcoming($history, $month);
        $notice   = sanitize_key($_GET['ims_notice'] ?? '');
        $errors   = [
            'amount' => '日額は、0以上の整数（円）で入力してください。',
            'month'  => '適用を始める月度が正しくありません。',
            'failed' => '保存できませんでした。もう一度お試しください。',
        ];
        ?>
        <div class="wrap ims-admin">
            <h1>在宅ワーク手当</h1>

            <?php if ($notice === 'saved') : ?>
                <div class="notice notice-success is-dismissible"><p>日額を保存しました。</p></div>
            <?php elseif (isset($errors[$notice])) : ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html($errors[$notice]); ?></p></div>
            <?php endif; ?>

            <p class="ims-note">
                在宅ワーク手当の1日あたりの金額です。全社員に共通で、社員が月次勤務表の「在宅」行で選んだ日数に掛けて計算します。<br>
                半日休を取り、残りの半日を自宅で働いた日は「半日在宅」の金額になります。<br>
                適用を始める月度より前の月と、<strong>最終承認済みの月の金額は変わりません。</strong><br>
                社員ごとの給与・手当設定に「在宅ワーク手当」を登録している場合は、二重にならないよう、どちらか一方にしてください。
            </p>
            <p>
                今月（<?php echo esc_html($month); ?>月度）の日額：<strong><?php echo esc_html($current !== null ? self::rates_label($current) : '未設定'); ?></strong>
                <?php foreach ($upcoming as $from => $rates) : ?>
                    <br>登録済みの今後の日額：<strong><?php echo esc_html(self::rates_label($rates)); ?></strong>（<?php echo esc_html($from); ?>月度から）
                <?php endforeach; ?>
            </p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="action" value="ims_save_remote_allowance">
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="full_amount">完全在宅の日額（円）</label></th>
                        <td><input type="text" inputmode="numeric" name="full_amount" id="full_amount" value="<?php echo esc_attr((string) ($current['full'] ?? '')); ?>" required></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="half_amount">半日在宅の日額（円）</label></th>
                        <td>
                            <input type="text" inputmode="numeric" name="half_amount" id="half_amount" value="<?php echo esc_attr((string) ($current['half'] ?? '')); ?>" required>
                            <p class="description">半日在宅に支給しない場合は 0 を入れてください。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="apply_from">適用を始める月度</label></th>
                        <td><input type="month" name="apply_from" id="apply_from" value="<?php echo esc_attr($month); ?>" required></td>
                    </tr>
                </table>
                <?php submit_button('保存する'); ?>
            </form>

            <h2>変更履歴</h2>
            <table class="widefat striped" style="max-width:860px;">
                <thead><tr><th>変更日時</th><th>完全在宅</th><th>半日在宅</th><th>適用を始める月度</th><th>変更した人</th></tr></thead>
                <tbody>
                <?php if ($history === []) : ?>
                    <tr><td colspan="5">まだ変更の記録はありません。</td></tr>
                <?php endif; ?>
                <?php foreach ($history as $row) : ?>
                    <?php $user = get_userdata((int) $row['changed_by']); ?>
                    <tr>
                        <td><?php echo esc_html((string) $row['changed_at']); ?></td>
                        <td><?php echo esc_html(MonthlyStatementCalculator::yen((int) $row['full_amount'])); ?></td>
                        <td><?php echo esc_html(MonthlyStatementCalculator::yen((int) $row['half_amount'])); ?></td>
                        <td><?php echo esc_html((string) $row['apply_from']); ?></td>
                        <td><?php echo esc_html($user ? $user->display_name : '（不明）'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /** @param array{full:int, half:int} $rates */
    private static function rates_label(array $rates): string
    {
        return '完全在宅 ' . MonthlyStatementCalculator::yen($rates['full']) . '／半日在宅 ' . MonthlyStatementCalculator::yen($rates['half']);
    }

    private static function redirect(string $notice): never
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
