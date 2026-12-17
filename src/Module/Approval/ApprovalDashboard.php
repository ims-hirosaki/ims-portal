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
 *   と、承認者（ims_approve）向けの「承認待ち一覧」ウィジェット（5o-2。00 §3.2.3）。ウィジェットの中身は
 *   summary API の approver_widgets.pending_list を JS で読んで出す（ページの表示を止めない。取得中は仮の行を出す）。
 *
 * 件数の決め方は ApprovalDashboardCalculator。1回の表示で何度も呼ばれるので、人ごとに1回だけ数える。
 * 退職者には何も出さない（申請も承認もできないため）。
 */
final class ApprovalDashboard
{
    /** @var array<int, array{pending:int, returned:int}> */
    private static array $cache = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    private static array $assigned = [];

    public static function init(): void
    {
        add_action('ims_portal_register_tile', [self::class, 'register_tile']);
        add_filter('ims_portal_summary_contribute', [self::class, 'contribute_summary'], 10, 2);
        add_action('ims_portal_dashboard_top', [self::class, 'render_status_card'], 20); // 打刻の「本日の勤務状況」（10）の後
        add_action('ims_portal_dashboard_top', [self::class, 'render_pending_widget'], 30); // ステータスカードの下（§3.2.3）
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
    }

    /** @return array{pending:int, returned:int} */
    public static function counts(int $user_id): array
    {
        if (!isset(self::$cache[$user_id])) {
            $assigned = self::assigned($user_id);
            self::$cache[$user_id] = ApprovalDashboardCalculator::counts(
                count($assigned),
                ApprovalRepository::count_own_by_status($user_id, ApprovalStateMachine::REJECTED)
            );
        }
        return self::$cache[$user_id];
    }

    /** @return array<int, array<string, mixed>> 自分が現在のステップの承認者になっている審査中の申請（提出の古い順） */
    private static function assigned(int $user_id): array
    {
        if (!isset(self::$assigned[$user_id])) {
            self::$assigned[$user_id] = ApprovalReviewCalculator::assigned_to(ApprovalRepository::pending_with_steps(), $user_id);
        }
        return self::$assigned[$user_id];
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
        // 🔔を押したときに開く画面（00 §3.3。差し戻し → 申請履歴、承認待ちだけ → 承認待ち。打刻漏れより先）
        $summary['badge_links']['approval'] = [
            'url'   => ApprovalPage::url(['tab' => $c['returned'] > 0 ? 'history' : 'review']),
            'order' => 10,
        ];

        // 承認者向けウィジェット（§5.3。承認者でない人の分はコアの SummaryAggregator が外す）
        if (user_can($user_id, 'ims_approve')) {
            $widgets = isset($summary['approver_widgets']) && is_array($summary['approver_widgets']) ? $summary['approver_widgets'] : [];
            $widgets['pending_list'] = ApprovalDashboardCalculator::pending_list(
                self::assigned($user_id),
                [ApprovalViewParts::class, 'user_name'],
                static fn(int $id): string => ApprovalPage::url(['tab' => 'review', 'id' => $id]),
                current_time('Y')
            );
            $summary['approver_widgets'] = $widgets;
        }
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

    /**
     * 承認者向けの「承認待ち一覧」ウィジェットの枠（§3.2.3）。中身は approval-dashboard.js が summary API から読んで入れる。
     * 読み込めなかったときは「承認待ち」タブへのリンクだけ出す。
     */
    public static function render_pending_widget(): void
    {
        $user_id = get_current_user_id();
        if ($user_id <= 0 || !current_user_can('ims_approve') || UserRepository::is_retired($user_id)) {
            return;
        }
        $all = ApprovalPage::url(['tab' => 'review']);
        ?>
        <section class="ap-widget" id="ap-pending-widget" aria-labelledby="ap-pending-widget-title" aria-busy="true">
            <header class="ap-widget-head">
                <h2 class="ap-widget-title" id="ap-pending-widget-title"><?php esc_html_e('あなたへの承認待ち', 'ims-portal'); ?><span class="ap-widget-count" data-role="count" hidden></span></h2>
                <a class="ap-widget-all" href="<?php echo esc_url($all); ?>"><?php esc_html_e('承認待ちの一覧へ', 'ims-portal'); ?> →</a>
            </header>
            <ul class="ap-widget-list" data-role="list">
                <li class="ap-widget-skeleton" aria-hidden="true"><span></span><span></span><span></span></li>
                <li class="ap-widget-skeleton" aria-hidden="true"><span></span><span></span><span></span></li>
            </ul>
            <p class="ap-widget-empty" data-role="empty" hidden><?php esc_html_e('いま、あなたの確認を待っている申請はありません。', 'ims-portal'); ?></p>
            <p class="ap-widget-more" data-role="more" hidden></p>
            <p class="ap-widget-error" data-role="error" hidden><?php esc_html_e('一覧を読み込めませんでした。「承認待ちの一覧へ」から確認してください。', 'ims-portal'); ?></p>
        </section>
        <?php
    }

    /** ダッシュボードでだけ専用の CSS・JS を読み込む（JS は承認者だけ）。 */
    public static function enqueue(): void
    {
        if (!Router::is_dashboard_request()) {
            return;
        }
        wp_enqueue_style('ims-approval-dashboard', IMS_PORTAL_URL . 'assets/css/approval-dashboard.css', ['ims-portal-layout'], IMS_PORTAL_VERSION);
        if (current_user_can('ims_approve')) {
            wp_enqueue_script('ims-approval-dashboard', IMS_PORTAL_URL . 'assets/js/approval-dashboard.js', ['ims-portal-js'], IMS_PORTAL_VERSION, true);
        }
    }
}
