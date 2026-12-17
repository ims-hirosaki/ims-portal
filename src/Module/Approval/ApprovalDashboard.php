<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Core\Router;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ダッシュボード（/portal/）への稟議の寄与（00 §3.2.2・§3.2.4・§3.3・§5.3。5o-1）。コアは変えず、フックで自己登録する。
 *
 * ・ims_portal_register_tile … 「申請・承認」タイル（差し戻しは朱、承認待ちは金のバッジ）
 * ・ims_portal_summary_contribute … pending_approvals・returned_approvals と、🔔 の数（badge_count['approval']）
 * ・ims_portal_dashboard_top … 「申請・承認」ステータスカード（承認待ち・差し戻しの件数）
 *
 * 件数の決め方は ApprovalDashboardCalculator。1回の表示で何度も呼ばれるので、人ごとに1回だけ数える。
 * 退職者には何も出さない（申請も承認もできないため）。
 */
final class ApprovalDashboard
{
    /** @var array<int, array{pending:int, returned:int}> */
    private static array $cache = [];

    public static function init(): void
    {
        add_action('ims_portal_register_tile', [self::class, 'register_tile']);
        add_filter('ims_portal_summary_contribute', [self::class, 'contribute_summary'], 10, 2);
        add_action('ims_portal_dashboard_top', [self::class, 'render_status_card'], 20); // 打刻の「本日の勤務状況」（10）の後
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
    }

    /** @return array{pending:int, returned:int} */
    public static function counts(int $user_id): array
    {
        if (!isset(self::$cache[$user_id])) {
            $assigned = ApprovalReviewCalculator::assigned_to(ApprovalRepository::pending_with_steps(), $user_id);
            self::$cache[$user_id] = ApprovalDashboardCalculator::counts(
                count($assigned),
                ApprovalRepository::count_own_by_status($user_id, ApprovalStateMachine::REJECTED)
            );
        }
        return self::$cache[$user_id];
    }

    public static function register_tile(string $registry_class): void
    {
        $registry_class::add([
            'id'       => 'approval',
            'label'    => __('申請・承認', 'ims-portal'),
            'icon'     => '',
            'url'      => '/portal/approval/',
            'desc'     => __('各種申請・承認', 'ims-portal'),
            'priority' => 40, // §3.2.4 の並び：打刻（10）・月次勤務表（20）・交通費・申請・承認・マイページ（90）
            'caps'     => ['ims_use_portal'],
            'badge'    => static function (int $user_id): ?array {
                return UserRepository::is_retired($user_id) ? null : ApprovalDashboardCalculator::tile_badge(self::counts($user_id));
            },
        ]);
    }

    public static function contribute_summary(array $summary, int $user_id): array
    {
        if ($user_id <= 0 || UserRepository::is_retired($user_id)) {
            return $summary;
        }
        $c = self::counts($user_id);
        $summary['pending_approvals']  = $c['pending'];
        $summary['returned_approvals'] = $c['returned'];
        if (!isset($summary['badge_count']) || !is_array($summary['badge_count'])) {
            $summary['badge_count'] = [];
        }
        $summary['badge_count']['approval'] = ApprovalDashboardCalculator::badge_total($c);
        return $summary;
    }

    public static function render_status_card(): void
    {
        $user_id = get_current_user_id();
        if ($user_id <= 0 || !current_user_can('ims_use_portal') || UserRepository::is_retired($user_id)) {
            return;
        }
        $card = ApprovalDashboardCalculator::status_card(self::counts($user_id), current_user_can('ims_approve'));
        $c    = self::counts($user_id);
        $href = $c['pending'] > 0 ? ApprovalPage::url(['tab' => 'review']) : ApprovalPage::url(['tab' => 'history']);
        ?>
        <div class="ap-status-row">
            <a class="ap-status-card is-<?php echo esc_attr($card['tone']); ?>" href="<?php echo esc_url($href); ?>">
                <span class="ap-status-card-label"><?php esc_html_e('申請・承認', 'ims-portal'); ?></span>
                <?php if ($card['empty'] !== '') : ?>
                    <span class="ap-status-card-empty"><?php echo esc_html($card['empty']); ?></span>
                <?php endif; ?>
                <span class="ap-status-card-lines">
                    <?php foreach ($card['lines'] as $line) : ?>
                        <span class="ap-status-card-line is-<?php echo esc_attr($line['tone']); ?>">
                            <span><?php echo esc_html($line['label']); ?></span>
                            <span class="ap-status-card-num"><?php echo esc_html((string) $line['count']); ?><small>件</small></span>
                        </span>
                    <?php endforeach; ?>
                </span>
            </a>
        </div>
        <?php
    }

    /** ダッシュボードでだけ専用CSSを読み込む。 */
    public static function enqueue(): void
    {
        if (!Router::is_dashboard_request()) {
            return;
        }
        wp_enqueue_style('ims-approval-dashboard', IMS_PORTAL_URL . 'assets/css/approval-dashboard.css', ['ims-portal-layout'], IMS_PORTAL_VERSION);
    }
}
