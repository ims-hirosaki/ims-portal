<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\User\AdminUserListPage;
use IMS\Module\User\EmployeeRepository;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 「社員管理 > 稟議管理」画面（05 §5.3 の④画面。Phase 5l-1：見るだけ）。
 *
 * ・上部のサマリー（承認待ち（全社）・差し戻し中・今月決裁完了・管理者取消）
 * ・フィルタ（申請の種類・ステータス・申請者・対象期間）と一覧（50件ずつ）
 * ・詳細（申請内容・承認ルート・承認ログ・勤怠への反映内容）
 * 管理者取消（confirmed → cancelled とロールバック）は 5l-2 でこの画面に足す。
 * 権限：ims_manage_masters（人事管理担当者以上。§5.3「hr_admin / administrator」）。
 * 下書きは本人だけのものなので出さない。
 */
final class AdminApprovalsPage
{
    public const MENU_SLUG = 'ims-approvals';
    private const CAP      = 'ims_manage_masters';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 12);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            AdminUserListPage::PARENT_SLUG, // 「社員管理」
            '稟議管理',
            '稟議管理',
            self::CAP,
            self::MENU_SLUG,
            [self::class, 'render']
        );
    }

    public static function enqueue($hook): void
    {
        if (!is_string($hook) || !str_contains($hook, self::MENU_SLUG)) {
            return;
        }
        wp_enqueue_style('ims-portal-tokens', IMS_PORTAL_URL . 'assets/css/ims-tokens.css', [], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-admin', IMS_PORTAL_URL . 'assets/css/admin.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
        // 詳細は申請・承認画面と同じ部品（ApprovalViewParts）で描くので、その見た目も読む（.ap-wrap 配下だけに効く）。
        wp_enqueue_style('ims-approval', IMS_PORTAL_URL . 'assets/css/approval.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-approval-admin', IMS_PORTAL_URL . 'assets/css/approval-admin.css', ['ims-admin', 'ims-approval'], IMS_PORTAL_VERSION);
    }

    public static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::MENU_SLUG], $args), admin_url('admin.php'));
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
        echo '<div class="wrap ims-admin ims-approval-admin">';
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id > 0) {
            self::render_detail($id);
        } else {
            self::render_list();
        }
        echo '<p class="ims-note ims-apadm-keep">すべての申請（取消・却下・取り下げを含む）は記録として残り、削除できません。</p>';
        echo '</div>';
    }

    private static function render_list(): void
    {
        $types    = RouteRepository::types();
        $f        = ApprovalAdminPresenter::filters(wp_unslash($_GET), array_column($types, 'id'));
        $result   = ApprovalRepository::admin_search($f, ApprovalAdminPresenter::PER_PAGE, ($f['page'] - 1) * ApprovalAdminPresenter::PER_PAGE);
        $summary  = ApprovalRepository::admin_summary(...array_values(ApprovalAdminPresenter::month_range(current_time('Y-m-d'))));
        $details  = ApprovalRepository::details_for(array_map('intval', array_column($result['rows'], 'id')));
        $year     = current_time('Y');
        $pages    = ApprovalAdminPresenter::total_pages($result['total']);
        $cards    = [
            ['承認待ち（全社）', $summary['pending'], ['status' => ApprovalStateMachine::PENDING]],
            ['差し戻し中', $summary['rejected'], ['status' => ApprovalStateMachine::REJECTED]],
            ['今月決裁完了', $summary['confirmed_this_month'], ['status' => ApprovalStateMachine::CONFIRMED]],
            ['管理者取消', $summary['cancelled'], ['status' => ApprovalStateMachine::CANCELLED]],
        ];
        ?>
        <h1>稟議管理</h1>

        <div class="ims-apadm-cards">
            <?php foreach ($cards as [$label, $count, $link]) : ?>
                <a class="ims-apadm-card" href="<?php echo esc_url(self::url($link)); ?>">
                    <span class="ims-apadm-card-label"><?php echo esc_html($label); ?></span>
                    <span class="ims-apadm-card-num"><?php echo esc_html((string) $count); ?><small>件</small></span>
                </a>
            <?php endforeach; ?>
        </div>

        <form method="get" class="ims-apadm-filter">
            <input type="hidden" name="page" value="<?php echo esc_attr(self::MENU_SLUG); ?>">
            <label>申請の種類
                <select name="type_id">
                    <option value="0">すべて</option>
                    <?php foreach ($types as $t) : ?>
                        <option value="<?php echo esc_attr((string) $t['id']); ?>" <?php selected($f['type_id'], $t['id']); ?>><?php echo esc_html($t['type_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>ステータス
                <select name="status">
                    <option value="">すべて</option>
                    <?php foreach (ApprovalAdminPresenter::statuses() as $st) : ?>
                        <option value="<?php echo esc_attr($st); ?>" <?php selected($f['status'], $st); ?>><?php echo esc_html(ApprovalStateMachine::label($st)); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>申請者
                <select name="user_id">
                    <option value="0">すべて</option>
                    <?php foreach (EmployeeRepository::list_employees(true) as $u) :
                        $code = UserRepository::get_employee_code((int) $u->ID); ?>
                        <option value="<?php echo esc_attr((string) $u->ID); ?>" <?php selected($f['user_id'], (int) $u->ID); ?>><?php echo esc_html(($code !== '' ? $code . ' ' : '') . $u->display_name); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>対象期間
                <span class="ims-apadm-range">
                    <input type="date" name="from" value="<?php echo esc_attr($f['from']); ?>" aria-label="対象期間（開始）"> 〜
                    <input type="date" name="to" value="<?php echo esc_attr($f['to']); ?>" aria-label="対象期間（終了）">
                </span>
            </label>
            <span class="ims-apadm-filter-actions">
                <button type="submit" class="button button-primary">絞り込む</button>
                <a class="button" href="<?php echo esc_url(self::url()); ?>">条件をクリア</a>
            </span>
        </form>

        <p class="ims-apadm-count"><?php echo esc_html($result['total'] . '件'); ?><?php if ($pages > 1) : ?>（<?php echo esc_html($f['page'] . ' / ' . $pages . 'ページ'); ?>）<?php endif; ?></p>

        <?php if ($result['rows'] === []) : ?>
            <p>条件に合う申請はありません。</p>
        <?php else : ?>
        <table class="widefat striped ims-apadm-table">
            <thead>
                <tr>
                    <th scope="col">申請番号</th>
                    <th scope="col">申請者</th>
                    <th scope="col">種類</th>
                    <th scope="col">内容（対象日・区分・金額）</th>
                    <th scope="col">ステータス</th>
                    <th scope="col">ステップ</th>
                    <th scope="col">連携</th>
                    <th scope="col">提出日</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($result['rows'] as $row) :
                $rid    = (int) $row['id'];
                $status = (string) $row['status'];
                $link   = ApprovalAdminPresenter::linkage_label((bool) (int) $row['has_snapshot'], $status);
                ?>
                <tr>
                    <td><a href="<?php echo esc_url(self::url(['id' => $rid])); ?>"><?php echo esc_html((string) $rid); ?></a></td>
                    <td><?php echo esc_html(ApprovalViewParts::user_name((int) $row['user_id'])); ?></td>
                    <td><?php echo esc_html((string) $row['type_name']); ?></td>
                    <td><a href="<?php echo esc_url(self::url(['id' => $rid])); ?>"><?php echo esc_html(ApprovalHistoryPresenter::summary(ApprovalFormDefinition::form_key((string) $row['type_code']), $details[$rid]['input'] ?? [], $year) ?: '（内容なし）'); ?></a></td>
                    <td><?php ApprovalViewParts::status_badge($status); ?></td>
                    <td><?php echo $status === ApprovalStateMachine::PENDING ? esc_html($row['current_step'] . ' / ' . $row['total_steps']) : '—'; ?></td>
                    <td><?php if ($link !== '') : ?><span class="ims-apadm-link"><?php echo esc_html($link); ?></span><?php endif; ?></td>
                    <td><?php echo esc_html($row['submitted_at'] ? mysql2date('Y/m/d H:i', (string) $row['submitted_at']) : '—'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <?php if ($pages > 1) : ?>
            <p class="ims-apadm-pager">
                <?php if ($f['page'] > 1) : ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg('paged', $f['page'] - 1)); ?>">← 前へ</a>
                <?php endif; ?>
                <?php if ($f['page'] < $pages) : ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg('paged', $f['page'] + 1)); ?>">次へ →</a>
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <?php
    }

    private static function render_detail(int $id): void
    {
        $row  = ApprovalRepository::find_with_type($id);
        $back = wp_get_referer() && str_contains((string) wp_get_referer(), self::MENU_SLUG) ? (string) wp_get_referer() : self::url();
        echo '<p><a href="' . esc_url($back) . '">← 稟議管理の一覧へ</a></p>';
        if ($row === null || (string) $row['status'] === ApprovalStateMachine::DRAFT) {
            echo '<div class="notice notice-error"><p>申請が見つかりません。</p></div>';
            return;
        }
        $status   = (string) $row['status'];
        $detail   = ApprovalRepository::details_for([$id])[$id] ?? ['input' => [], 'steps' => null];
        $logs     = ApprovalRepository::logs_for([$id])[$id] ?? [];
        $form_key = ApprovalFormDefinition::form_key((string) $row['type_code']);
        $applicant = ApprovalViewParts::user_name((int) $row['user_id']);
        $lines    = ApprovalAdminPresenter::snapshot_lines(ApprovalRepository::rollback_snapshot($id));
        $year     = current_time('Y');
        ?>
        <h1><?php echo esc_html($applicant); ?> さんの<?php echo esc_html((string) $row['type_name']); ?>（申請番号 <?php echo esc_html((string) $id); ?>）</h1>
        <div class="ap-wrap ims-apadm-detail">
            <p class="ap-review-head-meta">
                <?php ApprovalViewParts::status_badge($status); ?>
                <?php if ($row['submitted_at']) : ?><span><?php echo esc_html(mysql2date('Y年n月j日 H:i', (string) $row['submitted_at'])); ?> 提出</span><?php endif; ?>
                <?php if ($row['confirmed_at']) : ?><span><?php echo esc_html(mysql2date('Y年n月j日 H:i', (string) $row['confirmed_at'])); ?> 決裁完了</span><?php endif; ?>
            </p>

            <?php ApprovalViewParts::decision_alert($status, ApprovalHistoryPresenter::last_decision($logs, $status), false); ?>

            <h2 class="ap-hist-h">申請内容</h2>
            <?php ApprovalViewParts::fields(ApprovalHistoryPresenter::fields($form_key, $detail['input'], ApprovalViewParts::business_names(), $year)); ?>

            <h2 class="ap-hist-h">承認ルート</h2>
            <?php ApprovalViewParts::progress(ApprovalHistoryPresenter::route_progress((array) $detail['steps'], $status, (int) $row['current_step']), $applicant); ?>

            <?php if ($logs !== []) : ?>
                <h2 class="ap-hist-h">承認ログ</h2>
                <?php ApprovalViewParts::log(ApprovalHistoryPresenter::log_entries($logs), 0); ?>
            <?php endif; ?>

            <h2 class="ap-hist-h">勤怠への反映</h2>
            <?php if ($lines === []) : ?>
                <p class="ims-apadm-none">この申請で勤怠に反映した内容はありません。</p>
            <?php else : ?>
                <ul class="ims-apadm-lines">
                    <?php foreach ($lines as $line) : ?>
                        <li><?php echo esc_html($line); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php
    }
}
