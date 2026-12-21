<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ポータルのダッシュボードに出す有給のお知らせ（09 §5.7・§5.3。Phase 5z-11）。表示だけ（メール・Chat は使わない）。
 *
 * ・本人：年5日に届いていない／有効期限が近い（LeaveNoticeCalculator::staff）。「有給」タブへ案内する。
 * ・人事担当者（ims_manage_users）：「有給の付与を待っている人が ○人います」。付与の確認の画面へ案内する。
 * 条件が続くあいだは出し続ける（「確認しました」で消すものではない）。
 */
final class DashboardNotice
{
    /** @var array<string, mixed>|null 1回の表示で2度計算しないため */
    private static ?array $cache = null;

    public static function init(): void
    {
        add_action('ims_portal_dashboard_top', [self::class, 'render'], 6); // 交通費0円のお知らせ（5）の次、ステータスカードより上
        add_action('wp_enqueue_scripts', [self::class, 'enqueue'], 25);
    }

    /** @return array{staff: array<int, array<string, string>>, waiting: int} */
    private static function notices(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $uid      = get_current_user_id();
        $user     = $uid > 0 ? get_userdata($uid) : false;
        $settings = PaidLeaveSettings::get();
        $out      = ['staff' => [], 'waiting' => 0];
        if ($user && (string) $settings['start_date'] !== '') {
            $today = current_time('Y-m-d');
            if (user_can($user, 'ims_use_portal')) {
                $s = PaidLeaveStatusService::for_users([$user], $today)[$uid];
                $out['staff'] = LeaveNoticeCalculator::staff($s['grants'], $s['usages'], $s['five'], $today, (int) $s['day_hours'], (string) $s['terms']['end_date']);
            }
            if (user_can($user, 'ims_manage_users')) {
                $out['waiting'] = LeaveNoticeCalculator::waiting_count(DueGrantService::collect($today)['rows']);
            }
        }
        return self::$cache = $out;
    }

    public static function enqueue(): void
    {
        if (!\IMS\Core\Router::is_dashboard_request()) {
            return;
        }
        $n = self::notices();
        if ($n['staff'] !== [] || $n['waiting'] > 0) {
            wp_enqueue_style('ims-paid-leave-notice', IMS_PORTAL_URL . 'assets/css/paid-leave-notice.css', [], IMS_PORTAL_VERSION);
        }
    }

    public static function render(): void
    {
        $n = self::notices();
        if ($n['staff'] === [] && $n['waiting'] === 0) {
            return;
        }
        ?>
        <div class="pl-notices">
            <?php foreach ($n['staff'] as $item) : ?>
                <div class="pl-notice is-<?php echo esc_attr($item['tone']); ?>" role="status">
                    <p class="pl-notice-text"><?php echo esc_html($item['text']); ?></p>
                    <a class="pl-notice-link" href="<?php echo esc_url(home_url('/portal/attendance/?tab=' . StaffPortal::TAB)); ?>"><?php esc_html_e('有給の残日数を見る', 'ims-portal'); ?></a>
                </div>
            <?php endforeach; ?>
            <?php if ($n['waiting'] > 0) : ?>
                <div class="pl-notice is-warning" role="status">
                    <p class="pl-notice-text"><?php echo esc_html(sprintf('有給の付与を待っている人が %d人 います。出勤率を確かめて、付与してください。', $n['waiting'])); ?></p>
                    <a class="pl-notice-link" href="<?php echo esc_url(admin_url('admin.php?page=' . AdminGrantsPage::MENU_SLUG)); ?>"><?php esc_html_e('付与の確認を開く', 'ims-portal'); ?></a>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
