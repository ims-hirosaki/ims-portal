<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

use IMS\Module\User\EmployeeRepository;
use IMS\Module\User\MasterRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 「有給管理」の一覧（09 §5.2）と社員ごとの詳細・管理簿の印刷・CSV（§5.5）。見るだけ（書き込みはしない）。
 *
 * ・一覧：社員ごとに所属・入社日・前回の付与・残日数・いちばん近い有効期限・年5日の状況。
 *   絞り込み：所属・在籍状況・年5日に届いていない人・入社日が未登録の人。お知らせ中は金、期限切れは朱。
 * ・詳細（&user_id=）：付与の一覧・取得の一覧・年5日の期間。
 * ・印刷（admin-post）：年次有給休暇管理簿（基準日・日数・取得した日）を1枚に。
 * ・CSV（admin-post）：全員の一覧／社員ごとの管理簿。
 * 権限：ims_manage_users（hr_admin・administrator）。
 */
final class AdminListPage
{
    public const MENU_SLUG = 'ims-paid-leave';
    private const CAP      = 'ims_manage_users';
    private const CSV      = 'ims_paid_leave_csv';
    private const PRINT    = 'ims_paid_leave_print';

    private const STATUSES = ['在籍', '休職', '育児休業中', '出向', '退職'];

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 9);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_' . self::CSV, [self::class, 'handle_csv']);
        add_action('admin_post_' . self::PRINT, [self::class, 'handle_print']);
    }

    public static function register_menu(): void
    {
        add_menu_page('有給管理', '有給管理', self::CAP, self::MENU_SLUG, [self::class, 'render'], 'dashicons-calendar', 26.4);
        add_submenu_page(self::MENU_SLUG, '有給の一覧', '有給の一覧', self::CAP, self::MENU_SLUG, [self::class, 'render']);
    }

    public static function enqueue(string $hook): void
    {
        if (!str_contains($hook, self::MENU_SLUG) || str_contains($hook, AdminSettingsPage::MENU_SLUG) || str_contains($hook, AdminImportPage::MENU_SLUG) || str_contains($hook, AdminGrantsPage::MENU_SLUG)) {
            return;
        }
        wp_enqueue_style('ims-portal-tokens', IMS_PORTAL_URL . 'assets/css/ims-tokens.css', [], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-admin', IMS_PORTAL_URL . 'assets/css/admin.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-paid-leave-list', IMS_PORTAL_URL . 'assets/css/paid-leave-list.css', ['ims-admin'], IMS_PORTAL_VERSION);
    }

    // ── 一覧 ───────────────────────────────────────────────

    public static function render(): void
    {
        self::guard();
        $uid = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
        if ($uid > 0) {
            self::render_detail($uid);
            return;
        }

        $f = self::filters();
        $today   = current_time('Y-m-d');
        $users   = self::filtered_users($f);
        $all     = PaidLeaveStatusService::for_users($users, $today);
        $entries = [];
        foreach ($users as $u) {
            $s = $all[(int) $u->ID];
            if ($f['five'] && $s['five_state'] === EmployeeLeaveStatus::FIVE_OK) {
                continue;
            }
            if ($f['no_hire'] && $s['terms']['hire_date'] !== '') {
                continue;
            }
            $entries[] = ['user' => $u, 'status' => $s];
        }
        $start = (string) PaidLeaveSettings::get()['start_date'];
        ?>
        <div class="wrap ims-admin ims-pl-list">
            <h1 class="wp-heading-inline">有給の一覧</h1>
            <a class="page-title-action" href="<?php echo esc_url(self::csv_url('summary', 0, $f)); ?>">この一覧を CSV で保存</a>
            <a class="page-title-action" href="<?php echo esc_url(self::csv_url('ledger', 0, $f)); ?>">管理簿（付与と取得）を CSV で保存</a>
            <hr class="wp-header-end">

            <?php if ($start === '') : ?>
                <div class="notice notice-warning"><p>「<a href="<?php echo esc_url(admin_url('admin.php?page=' . AdminSettingsPage::MENU_SLUG)); ?>">設定</a>」で管理を始めた日が入っていません。
                    今の残日数を取り込むまで、残日数は正しく出ません。</p></div>
            <?php endif; ?>

            <form method="get" class="ims-pl-filters">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::MENU_SLUG); ?>">
                <label>所属
                    <select name="aff">
                        <option value="0">すべて</option>
                        <?php foreach (MasterRepository::all('affiliation', true) as $a) : ?>
                            <option value="<?php echo (int) $a['id']; ?>" <?php selected($f['aff'], (int) $a['id']); ?>><?php echo esc_html((string) ($a['name'] ?? '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>在籍状況
                    <select name="st">
                        <option value="">退職以外</option>
                        <?php foreach (self::STATUSES as $st) : ?>
                            <option value="<?php echo esc_attr($st); ?>" <?php selected($f['st'], $st); ?>><?php echo esc_html($st); ?></option>
                        <?php endforeach; ?>
                        <option value="all" <?php selected($f['st'], 'all'); ?>>すべて（退職も）</option>
                    </select>
                </label>
                <label><input type="checkbox" name="five" value="1" <?php checked($f['five']); ?>> 年5日に届いていない人</label>
                <label><input type="checkbox" name="nohire" value="1" <?php checked($f['no_hire']); ?>> 入社日が未登録の人</label>
                <button type="submit" class="button">絞り込む</button>
            </form>

            <p class="ims-pl-legend">
                <span class="ims-pl-chip is-notice">金</span> 年5日のお知らせ中（まだ届いていない）
                <span class="ims-pl-chip is-overdue">朱</span> 年5日の期限を過ぎて届かなかった
            </p>

            <table class="widefat striped ims-pl-table">
                <thead><tr>
                    <th>社員番号</th><th>氏名</th><th>所属</th><th>入社日</th><th>前回の付与</th>
                    <th>残日数</th><th>いちばん近い有効期限</th><th>年5日</th>
                </tr></thead>
                <tbody>
                <?php if ($entries === []) : ?>
                    <tr><td colspan="8">該当する社員はいません。</td></tr>
                <?php endif; ?>
                <?php foreach ($entries as $e) :
                    $u = $e['user'];
                    $s = $e['status'];
                    $b = $s['balance'];
                    $last = $s['last_grant'];
                    $next = $b['next_expiry'];
                    $five = $s['five']['current'];
                    ?>
                    <tr class="<?php echo esc_attr('is-' . $s['five_state']); ?>">
                        <td><?php echo esc_html((string) get_user_meta($u->ID, 'employee_code', true)); ?></td>
                        <td><a href="<?php echo esc_url(self::detail_url((int) $u->ID)); ?>"><?php echo esc_html((string) $u->display_name); ?></a>
                            <?php if ((string) get_user_meta($u->ID, 'employment_status', true) === '退職') : ?><span class="ims-pl-tag">退職</span><?php endif; ?></td>
                        <td><?php echo esc_html(EmployeeRepository::org_label((int) $u->ID)); ?></td>
                        <td><?php echo $s['terms']['hire_date'] !== '' ? esc_html(self::date_label($s['terms']['hire_date'])) : '<span class="ims-pl-missing">未登録</span>'; ?></td>
                        <td><?php echo $last ? esc_html(self::date_label((string) $last['grant_date']) . '　' . EmployeeLeaveStatus::amount_label((float) $last['granted_days'], (int) $last['granted_hours'])) : '—'; ?></td>
                        <td class="ims-pl-num<?php echo $b['remaining'] < 0 ? ' is-negative' : ''; ?>"><?php echo esc_html(BalanceCalculator::label((int) $b['remaining'], (int) $s['day_hours'])); ?></td>
                        <td><?php echo $next ? esc_html(self::date_label((string) $next['date']) . '（' . BalanceCalculator::label((int) $next['units'], (int) $s['day_hours']) . '）') : '—'; ?></td>
                        <td><?php echo esc_html(self::five_cell($s, $five)); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="description">残日数は今日（<?php echo esc_html(self::date_label($today)); ?>）の時点です。決裁済みの先の日付の有給は、まだ引いていません。</p>
        </div>
        <?php
    }

    /** @param array<string,mixed> $s */
    private static function five_cell(array $s, ?array $five): string
    {
        if ($s['five_state'] === EmployeeLeaveStatus::FIVE_OVERDUE) {
            return '期限を過ぎて届かなかった';
        }
        if ($five === null) {
            return '—';
        }
        $text = sprintf('%s / %s日（%sまで）', EmployeeLeaveStatus::days_label((float) $five['taken']), EmployeeLeaveStatus::days_label((float) $five['required']), self::date_label((string) $five['end']));
        if ($five['met']) {
            return $text . ' 達成';
        }
        return $text . ($five['notice_due'] ? ' あと' . EmployeeLeaveStatus::days_label((float) $five['shortfall']) . '日' : '');
    }

    // ── 詳細 ───────────────────────────────────────────────

    private static function render_detail(int $uid): void
    {
        $user = get_userdata($uid);
        if (!$user) {
            echo '<div class="wrap"><p>社員が見つかりません。</p></div>';
            return;
        }
        $today = current_time('Y-m-d');
        $s     = PaidLeaveStatusService::with_approval_refs(PaidLeaveStatusService::for_users([$user], $today))[$uid];
        $b     = $s['balance'];
        $dh    = (int) $s['day_hours'];
        $used_by_grant = [];
        foreach ($b['grants'] as $g) {
            $used_by_grant[(int) $g['id']] = $g;
        }
        ?>
        <div class="wrap ims-admin ims-pl-list ims-pl-detail">
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=' . self::MENU_SLUG)); ?>">← 有給の一覧へ</a></p>
            <h1 class="wp-heading-inline"><?php echo esc_html((string) $user->display_name); ?>さんの有給</h1>
            <a class="page-title-action" href="<?php echo esc_url(self::print_url($uid)); ?>" target="_blank" rel="noopener">管理簿を印刷</a>
            <a class="page-title-action" href="<?php echo esc_url(self::csv_url('ledger', $uid, [])); ?>">管理簿を CSV で保存</a>
            <hr class="wp-header-end">
            <?php $back = AdminGrantActions::render_notice(); // 追加付与・取消の結果（5z-6） ?>

            <div class="ims-pl-cards">
                <div class="ims-pl-card"><span>残日数（今日の時点）</span><strong class="<?php echo $b['remaining'] < 0 ? 'is-negative' : ''; ?>"><?php echo esc_html(BalanceCalculator::label((int) $b['remaining'], $dh)); ?></strong>
                    <?php if ($b['scheduled'] > 0) : ?><small>このほか、決裁済みの先の予定 <?php echo esc_html(BalanceCalculator::label((int) $b['scheduled'], $dh)); ?></small><?php endif; ?></div>
                <div class="ims-pl-card"><span>いちばん近い有効期限</span><strong><?php echo $b['next_expiry'] ? esc_html(self::date_label((string) $b['next_expiry']['date'])) : '—'; ?></strong>
                    <?php if ($b['next_expiry']) : ?><small>この日を過ぎると <?php echo esc_html(BalanceCalculator::label((int) $b['next_expiry']['units'], $dh)); ?> が消えます</small><?php endif; ?></div>
                <div class="ims-pl-card"><span>時間休（今の1年）</span><strong>あと <?php echo (int) $s['hourly']['remaining_hours']; ?>時間</strong>
                    <small><?php echo (int) $s['hourly']['limit_hours']; ?>時間（5日分）のうち <?php echo (int) $s['hourly']['used_hours']; ?>時間 使用</small></div>
                <div class="ims-pl-card"><span>社員情報</span><strong><?php echo esc_html($s['terms']['hire_date'] !== '' ? self::date_label($s['terms']['hire_date']) . '入社' : '入社日 未登録'); ?></strong>
                    <small>1日分 <?php echo $dh; ?>時間・<?php echo esc_html($s['terms']['annual_work_days'] !== '' ? '年' . $s['terms']['annual_work_days'] . '日' : ($s['terms']['weekly_work_days'] !== '' ? '週' . $s['terms']['weekly_work_days'] . '日' : '週の日数 未登録')); ?>
                        <?php if ($s['terms']['end_date'] !== '') : ?>・<?php echo esc_html(self::date_label($s['terms']['end_date'])); ?>退職<?php endif; ?></small></div>
            </div>
            <?php if ($b['retired']) : ?>
                <div class="notice notice-info inline"><p>退職日を過ぎているため、残日数は0として扱います。退職日の時点の残りは <?php echo esc_html(BalanceCalculator::label((int) $b['at_retirement'], $dh)); ?> でした。</p></div>
            <?php endif; ?>

            <h2>付与</h2>
            <table class="widefat striped ims-pl-table">
                <thead><tr><th>付与日</th><th>種別</th><th>付与した日数</th><th>使った分</th><th>消えた分</th><th>残り</th><th>有効期限</th><th>根拠・備考</th><th></th></tr></thead>
                <tbody>
                <?php if ($s['grants'] === []) : ?><tr><td colspan="9">付与の記録はありません。</td></tr><?php endif; ?>
                <?php foreach ($s['grants'] as $g) :
                    $calc   = $used_by_grant[(int) $g['id']] ?? null;
                    $voided = !empty($g['voided_at']);
                    ?>
                    <tr class="<?php echo $voided ? 'is-voided' : ''; ?>">
                        <td><?php echo esc_html(self::date_label((string) $g['grant_date'])); ?></td>
                        <td><?php echo esc_html(EmployeeLeaveStatus::grant_type_label((string) $g['grant_type'])); ?></td>
                        <td><?php echo esc_html(EmployeeLeaveStatus::amount_label((float) $g['granted_days'], (int) $g['granted_hours'])); ?></td>
                        <td><?php echo $calc ? esc_html(BalanceCalculator::label((int) $calc['used'] + (int) $calc['debt_paid'], $dh)) : '—'; ?></td>
                        <td><?php echo $calc ? esc_html(BalanceCalculator::label((int) $calc['expired'], $dh)) : '—'; ?></td>
                        <td><?php echo $voided ? '取り消し済み' : ($calc ? esc_html($calc['status'] === 'future' ? '（付与日前）' : BalanceCalculator::label((int) $calc['remaining'], $dh)) : '—'); ?></td>
                        <td><?php echo (float) $g['granted_days'] <= 0 && (int) $g['granted_hours'] <= 0 ? '—' : esc_html(self::date_label((string) $g['expires_on'])); ?></td>
                        <td><?php echo esc_html(self::grant_note($g)); ?></td>
                        <td><?php AdminGrantActions::render_void_form($g, $back['notice'] === 'void_invalid' && (int) ($back['input']['grant_id'] ?? 0) === (int) $g['id']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php AdminGrantActions::render_extra_form($uid, $back['notice'] === 'add_invalid' ? $back['input'] : [], $back['notice'] === 'add_invalid'); ?>

            <h2>年5日の取得状況</h2>
            <table class="widefat striped ims-pl-table">
                <thead><tr><th>期間</th><th>取らせる日数</th><th>取った日数</th><th>状態</th></tr></thead>
                <tbody>
                <?php if ($s['five']['periods'] === []) : ?><tr><td colspan="4">対象の付与（10日以上の法定の付与）はまだありません。</td></tr><?php endif; ?>
                <?php foreach (array_reverse($s['five']['periods']) as $p) : ?>
                    <tr class="<?php echo $p['overdue'] ? 'is-overdue' : ($p['notice_due'] ? 'is-notice' : ''); ?>">
                        <td><?php echo esc_html(self::date_label((string) $p['start']) . '〜' . self::date_label((string) $p['end'])); ?><?php echo $p['merged'] ? '（期間が重なるためまとめた）' : ''; ?></td>
                        <td><?php echo esc_html(EmployeeLeaveStatus::days_label((float) $p['required'])); ?>日</td>
                        <td><?php echo esc_html(EmployeeLeaveStatus::days_label((float) $p['taken'])); ?>日</td>
                        <td><?php echo esc_html($p['met'] ? '達成' : ($p['overdue'] ? '期限を過ぎて届かなかった' : 'あと' . EmployeeLeaveStatus::days_label((float) $p['shortfall']) . '日' . ($p['notice_due'] ? '（お知らせ中）' : ''))); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2>取得</h2>
            <table class="widefat striped ims-pl-table">
                <thead><tr><th>日付</th><th>区分</th><th>使った付与</th><th>申請番号</th></tr></thead>
                <tbody>
                <?php if ($s['usages'] === []) : ?><tr><td colspan="4">管理を始めた日からの取得はありません。</td></tr><?php endif; ?>
                <?php foreach (array_reverse(self::usages_with_source($s)) as $u) : ?>
                    <tr>
                        <td><?php echo esc_html(self::date_label((string) $u['date'])); ?></td>
                        <td><?php echo esc_html(EmployeeLeaveStatus::usage_label($u)); ?></td>
                        <td><?php echo esc_html((string) $u['source']); ?></td>
                        <td><?php echo !empty($u['approval_id']) ? esc_html((string) (int) $u['approval_id']) : '—'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="description">取得は、勤怠の「有給・半日休・時間休」の日から数えています（管理を始めた日より前は数えません）。申請番号は、その日のもとになった決裁済みの有給休暇申請です（申請を通さずに付けた日は「—」）。</p>
        </div>
        <?php
    }

    /**
     * 取得の一覧に「どの付与から使ったか」を付ける（先の日付の予定は「先の予定」）。
     *
     * @param array<string,mixed> $s
     * @return array<int, array<string,mixed>>
     */
    private static function usages_with_source(array $s): array
    {
        $grant_dates = [];
        foreach ($s['grants'] as $g) {
            $grant_dates[(int) $g['id']] = self::date_label((string) $g['grant_date']) . '付与';
        }
        $taken = $s['balance']['usages'];
        $out   = [];
        $i     = 0;
        foreach ($s['usages'] as $u) {
            $source = '先の予定';
            if (isset($taken[$i]) && $taken[$i]['date'] === $u['date']) {
                $parts = [];
                foreach ($taken[$i]['from'] as $gid => $_units) {
                    $parts[] = $grant_dates[(int) $gid] ?? '';
                }
                if ($taken[$i]['shortage'] > 0) {
                    $parts[] = '足りない分 ' . BalanceCalculator::label((int) $taken[$i]['shortage'], (int) $s['day_hours']);
                }
                $source = implode('・', array_filter($parts));
                $i++;
            }
            $out[] = $u + ['source' => $source];
        }
        return $out;
    }

    /** @param array<string,mixed> $g */
    private static function grant_note(array $g): string
    {
        $parts = [];
        if (!empty($g['voided_at'])) {
            $by      = get_userdata((int) ($g['voided_by'] ?? 0));
            $parts[] = '取り消し ' . substr((string) $g['voided_at'], 0, 10) . ($by ? '（' . $by->display_name . '）' : '') . (empty($g['void_reason']) ? '' : '：' . $g['void_reason']);
        }
        if (($g['grant_type'] ?? '') === GrantRepository::TYPE_STATUTORY && $g['service_months'] !== null) {
            $parts[] = '勤続' . (int) $g['service_months'] . 'か月' . ((int) $g['is_proportional'] === 1 ? '・比例付与' : '');
        }
        if (!empty($g['note'])) {
            $parts[] = (string) $g['note'];
        }
        $creator = get_userdata((int) ($g['created_by'] ?? 0));
        if ($creator) {
            $parts[] = '登録：' . $creator->display_name;
        }
        return implode('　', $parts);
    }

    // ── CSV ───────────────────────────────────────────────

    public static function handle_csv(): void
    {
        self::guard();
        check_admin_referer(self::CSV);

        $kind = sanitize_key($_GET['kind'] ?? 'summary');
        $uid  = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
        $today = current_time('Y-m-d');
        if ($uid > 0) {
            $user  = get_userdata($uid);
            $users = $user ? [$user] : [];
        } else {
            $users = self::filtered_users(self::filters());
        }
        $all     = PaidLeaveStatusService::for_users($users, $today);
        if ($kind === 'ledger') {
            $all = PaidLeaveStatusService::with_approval_refs($all);
        }
        $f       = self::filters();
        $entries = [];
        foreach ($users as $u) {
            $s = $all[(int) $u->ID];
            if ($uid === 0 && (($f['five'] && $s['five_state'] === EmployeeLeaveStatus::FIVE_OK) || ($f['no_hire'] && $s['terms']['hire_date'] !== ''))) {
                continue;
            }
            $entries[] = [
                'code'              => (string) get_user_meta($u->ID, 'employee_code', true),
                'name'              => (string) $u->display_name,
                'org'               => EmployeeRepository::org_label((int) $u->ID),
                'employment_status' => (string) (get_user_meta($u->ID, 'employment_status', true) ?: '在籍'),
                'status'            => $s,
            ];
        }
        $rows = $kind === 'ledger' ? LedgerCsvBuilder::ledger_rows($entries, $today) : LedgerCsvBuilder::summary_rows($entries);
        $name = ($kind === 'ledger' ? 'ims_paid_leave_ledger_' : 'ims_paid_leave_') . ($uid > 0 ? ($entries[0]['code'] ?? $uid) . '_' : '') . current_time('Ymd') . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '"');
        echo LedgerCsvBuilder::to_csv($rows); // phpcs:ignore WordPress.Security.EscapeOutput — CSV 本文
        exit;
    }

    // ── 印刷（年次有給休暇管理簿） ─────────────────────────

    public static function handle_print(): void
    {
        self::guard();
        check_admin_referer(self::PRINT);
        $uid  = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
        $user = $uid > 0 ? get_userdata($uid) : false;
        if (!$user) {
            wp_die(esc_html__('社員が見つかりません。', 'ims-portal'), '', ['response' => 404]);
        }
        $today = current_time('Y-m-d');
        $s     = PaidLeaveStatusService::with_approval_refs(PaidLeaveStatusService::for_users([$user], $today))[$uid];
        $ledger = LedgerCsvBuilder::ledger_rows([[
            'code' => (string) get_user_meta($uid, 'employee_code', true), 'name' => (string) $user->display_name, 'status' => $s,
        ]], $today);
        array_shift($ledger);
        $css = static fn(string $file): string => IMS_PORTAL_URL . 'assets/css/' . $file . '?ver=' . rawurlencode(IMS_PORTAL_VERSION);

        nocache_headers();
        header('Content-Type: text/html; charset=UTF-8');
        ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html('年次有給休暇管理簿　' . $user->display_name); ?></title>
<link rel="stylesheet" href="<?php echo esc_url($css('ims-tokens.css')); ?>">
<link rel="stylesheet" href="<?php echo esc_url($css('paid-leave-ledger-print.css')); ?>">
</head>
<body class="pl-print">
<div class="pl-toolbar">
    <button type="button" onclick="window.print()">印刷する／PDFとして保存</button>
    <span>用紙は「A4」「縦向き」。印刷の画面で「送信先」を「PDFに保存」にすると、PDFファイルとして保存できます。</span>
</div>
<section class="pl-sheet">
    <h1>年次有給休暇管理簿</h1>
    <dl class="pl-meta">
        <div><dt>社員番号</dt><dd><?php echo esc_html((string) get_user_meta($uid, 'employee_code', true)); ?></dd></div>
        <div><dt>氏名</dt><dd><?php echo esc_html((string) $user->display_name); ?></dd></div>
        <div><dt>所属</dt><dd><?php echo esc_html(EmployeeRepository::org_label($uid)); ?></dd></div>
        <div><dt>入社日</dt><dd><?php echo esc_html($s['terms']['hire_date'] !== '' ? self::date_label($s['terms']['hire_date']) : '未登録'); ?></dd></div>
        <div><dt>残日数</dt><dd><?php echo esc_html(BalanceCalculator::label((int) $s['balance']['remaining'], (int) $s['day_hours'])); ?>（<?php echo esc_html(self::date_label($today)); ?>時点）</dd></div>
    </dl>
    <table class="pl-table">
        <thead><tr><th>記録</th><th>日付</th><th>内容</th><th>日数</th><th>有効期限</th><th>備考</th></tr></thead>
        <tbody>
        <?php if ($ledger === []) : ?><tr><td colspan="6">記録はありません。</td></tr><?php endif; ?>
        <?php foreach ($ledger as $l) : ?>
            <tr class="<?php echo $l[2] === '付与' ? 'is-grant' : ''; ?>">
                <td><?php echo esc_html($l[2]); ?></td>
                <td><?php echo esc_html(self::date_label($l[3])); ?></td>
                <td><?php echo esc_html($l[4]); ?></td>
                <td><?php echo esc_html($l[5]); ?></td>
                <td><?php echo esc_html($l[6] !== '' ? self::date_label($l[6]) : ''); ?></td>
                <td><?php echo esc_html($l[7]); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="pl-foot">出力日：<?php echo esc_html(self::date_label($today)); ?>　取得は管理を始めた日（<?php echo esc_html(PaidLeaveSettings::get()['start_date'] !== '' ? self::date_label((string) PaidLeaveSettings::get()['start_date']) : '未設定'); ?>）以降の分です。</p>
</section>
</body>
</html>
        <?php
        exit;
    }

    // ── 部品 ───────────────────────────────────────────────

    /** @return array{aff:int, st:string, five:bool, no_hire:bool} */
    private static function filters(): array
    {
        $st = sanitize_text_field(wp_unslash((string) ($_GET['st'] ?? '')));
        return [
            'aff'     => isset($_GET['aff']) ? (int) $_GET['aff'] : 0,
            'st'      => in_array($st, array_merge(self::STATUSES, ['all']), true) ? $st : '',
            'five'    => !empty($_GET['five']),
            'no_hire' => !empty($_GET['nohire']),
        ];
    }

    /**
     * 所属・在籍状況で絞った社員（社員番号の順）。
     *
     * @param array{aff:int, st:string} $f
     * @return array<int, \WP_User>
     */
    private static function filtered_users(array $f): array
    {
        $users = [];
        foreach (EmployeeRepository::list_employees(true) as $u) {
            $status = (string) (get_user_meta($u->ID, 'employment_status', true) ?: '在籍');
            if ($f['st'] === '' && $status === '退職') {
                continue;
            }
            if (!in_array($f['st'], ['', 'all'], true) && $status !== $f['st']) {
                continue;
            }
            if ($f['aff'] > 0 && (int) get_user_meta($u->ID, 'affiliation_id', true) !== $f['aff']) {
                continue;
            }
            if (!user_can($u, 'ims_use_portal')) {
                continue; // ポータルを使わないアカウント（システム用など）は出さない
            }
            $users[(string) get_user_meta($u->ID, 'employee_code', true) . "\0" . $u->ID] = $u;
        }
        ksort($users, SORT_STRING);
        return array_values($users);
    }

    private static function detail_url(int $uid): string
    {
        return add_query_arg(['page' => self::MENU_SLUG, 'user_id' => $uid], admin_url('admin.php'));
    }

    /** @param array<string,mixed> $f */
    private static function csv_url(string $kind, int $uid, array $f): string
    {
        $args = ['action' => self::CSV, 'kind' => $kind];
        if ($uid > 0) {
            $args['user_id'] = $uid;
        } else {
            $args += array_filter(['aff' => $f['aff'] ?? 0, 'st' => $f['st'] ?? '', 'five' => !empty($f['five']) ? 1 : 0, 'nohire' => !empty($f['no_hire']) ? 1 : 0]);
        }
        return wp_nonce_url(add_query_arg($args, admin_url('admin-post.php')), self::CSV);
    }

    private static function print_url(int $uid): string
    {
        return wp_nonce_url(add_query_arg(['action' => self::PRINT, 'user_id' => $uid], admin_url('admin-post.php')), self::PRINT);
    }

    private static function date_label(string $date): string
    {
        $ts = strtotime($date);
        return $ts === false || $date === '' ? $date : date('Y年n月j日', $ts);
    }

    private static function guard(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }
}
