<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給管理 > 付与の確認（09 §5.3。Phase 5z-7）。
 *
 * 付与日が来た（または30日以内に来る）社員の一覧に、計算した日数と根拠を出す。人事担当者が出勤率8割を勤務表で確かめ、
 * チェックした人をまとめて［付与する］。8割に届かなかった人は［今回は付与しない］で理由を残す（0日の法定の付与として記録）。
 * ・日数は直せる。直したら理由が要る。付与日より前は付与できない。
 * ・保存の前に対象を計算し直す（画面を開いたあとにほかの人が付与していたら、まとめて取りやめる）。
 * 権限：ims_manage_users。
 */
final class AdminGrantsPage
{
    public const MENU_SLUG = 'ims-paid-leave-grants';
    private const CAP      = 'ims_manage_users';
    private const ACTION   = 'ims_paid_leave_decide_grants';
    private const ERRORS   = 'ims_paid_leave_grants_errors_';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 10);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(AdminListPage::MENU_SLUG, '付与の確認', '付与の確認', self::CAP, self::MENU_SLUG, [self::class, 'render']);
    }

    public static function enqueue(string $hook): void
    {
        if (!str_contains($hook, self::MENU_SLUG)) {
            return;
        }
        wp_enqueue_style('ims-portal-tokens', IMS_PORTAL_URL . 'assets/css/ims-tokens.css', [], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-admin', IMS_PORTAL_URL . 'assets/css/admin.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-paid-leave-grants', IMS_PORTAL_URL . 'assets/css/paid-leave-grants.css', ['ims-admin'], IMS_PORTAL_VERSION);
    }

    // ── 保存 ───────────────────────────────────────────────

    public static function handle(): void
    {
        self::guard();
        check_admin_referer(self::ACTION);

        $today = current_time('Y-m-d');
        $index = [];
        foreach (DueGrantService::collect($today)['rows'] as $r) {
            $index[$r['key']] = $r;
        }
        $text  = static fn(string $field, string $key): string => sanitize_text_field(wp_unslash((string) ($_POST[$field][$key] ?? '')));
        $input = [
            'pick'        => array_map('sanitize_text_field', wp_unslash((array) ($_POST['pick'] ?? []))),
            'days'        => array_map('sanitize_text_field', wp_unslash((array) ($_POST['days'] ?? []))),
            'reason'      => array_map('sanitize_text_field', wp_unslash((array) ($_POST['reason'] ?? []))),
            'skip_reason' => array_map('sanitize_text_field', wp_unslash((array) ($_POST['skip_reason'] ?? []))),
        ];
        $by  = get_current_user_id();
        $now = current_time('mysql');

        // ［今回は付与しない］（1人ずつ）
        $skip = sanitize_text_field(wp_unslash((string) ($_POST['skip'] ?? '')));
        if ($skip !== '') {
            $row = $index[$skip] ?? null;
            if ($row === null) {
                self::back('invalid', ['この人の付与は、すでに済んでいるか対象ではありません。画面を開き直してください。'], $input, $skip);
            }
            $reason = $text('skip_reason', $skip);
            $errors = DueGrantCalculator::check_skip($row['entry'], $reason);
            if ($errors !== []) {
                self::back('invalid', self::with_name($row, $errors), $input, $skip);
            }
            $saved = GrantRepository::insert_statutory([DueGrantCalculator::record((int) $row['user']->ID, $row['entry'], 0.0, $reason)], $by, $now);
            if ($saved instanceof \WP_Error) {
                self::back('invalid', [$saved->get_error_message()], $input, $skip);
            }
            self::back('skipped');
        }

        // ［付与する］（チェックした人をまとめて）
        $picks = array_values(array_unique($input['pick']));
        if ($picks === []) {
            self::back('invalid', ['付与する人にチェックを入れてください。'], $input);
        }
        $records = [];
        $errors  = [];
        foreach ($picks as $key) {
            $row = $index[$key] ?? null;
            if ($row === null) {
                $errors[] = '選んだ人のうち、すでに付与が済んでいるか対象ではない人がいます。画面を開き直してください。';
                continue;
            }
            $checked = DueGrantCalculator::check_grant($row['entry'], $text('days', $key), $text('reason', $key));
            if ($checked['errors'] !== []) {
                $errors = array_merge($errors, self::with_name($row, $checked['errors']));
                continue;
            }
            $records[] = DueGrantCalculator::record((int) $row['user']->ID, $row['entry'], (float) $checked['days'], $text('reason', $key));
        }
        if ($errors !== []) {
            self::back('invalid', array_values(array_unique($errors)), $input);
        }
        $saved = GrantRepository::insert_statutory($records, $by, $now);
        if ($saved instanceof \WP_Error) {
            self::back('invalid', [$saved->get_error_message()], $input);
        }
        self::back('granted', [], [], '', (int) $saved);
    }

    // ── 画面 ───────────────────────────────────────────────

    public static function render(): void
    {
        self::guard();
        $today    = current_time('Y-m-d');
        $settings = PaidLeaveSettings::get();
        $data     = DueGrantService::collect($today);
        $rows     = $data['rows'];
        $ready    = count(array_filter($rows, static fn(array $r): bool => $r['entry']['ready']));

        $notice = sanitize_key($_GET['pl_notice'] ?? '');
        $failed = [];
        if ($notice === 'invalid') {
            $failed = get_transient(self::ERRORS . get_current_user_id());
            delete_transient(self::ERRORS . get_current_user_id());
            $failed = is_array($failed) ? $failed : [];
        }
        $in       = (array) ($failed['input'] ?? []);
        $open     = (string) ($failed['open'] ?? '');
        $has_in   = $in !== [];
        ?>
        <div class="wrap ims-admin ims-pl-grants">
            <h1>付与の確認</h1>

            <?php if ($notice === 'granted') : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo (int) ($_GET['n'] ?? 0); ?>人に付与しました。</p></div>
            <?php elseif ($notice === 'skipped') : ?>
                <div class="notice notice-success is-dismissible"><p>「付与しない」として記録しました。管理簿に理由とともに残ります。</p></div>
            <?php elseif ($notice === 'invalid') : ?>
                <div class="notice notice-error"><p>保存していません。</p>
                    <ul><?php foreach ((array) ($failed['errors'] ?? []) as $e) : ?><li><?php echo esc_html((string) $e); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>

            <?php if ((string) $settings['start_date'] === '') : ?>
                <div class="notice notice-warning"><p>「<a href="<?php echo esc_url(admin_url('admin.php?page=' . AdminSettingsPage::MENU_SLUG)); ?>">設定</a>」で管理を始めた日を入れると、ここに付与の対象が出ます。</p></div>
            <?php endif; ?>

            <div class="ims-pl-howto">
                <p><strong>付与の前に、出勤率が8割以上かを勤務表で確かめてください。</strong>
                    出勤率 ＝ 出勤した日 ÷ 働く決まりの日（「確かめる期間」の中で）。ポータルは欠勤の日数を数えていないため、自動では判定しません。</p>
                <ul>
                    <li>有給・業務上のけがや病気の休業・産前産後休業・育児休業・介護休業の日は、出勤した日として数えます。</li>
                    <li>「全員そろえる」で前倒しになった期間（2回目の付与の前）は、全部出勤したものとみなします。</li>
                    <li>8割に届かなかった人は［今回は付与しない］で理由を残してください。次の付与日には、また付与の対象になります。</li>
                </ul>
            </div>

            <?php if ($data['no_hire'] !== []) : ?>
                <p class="ims-pl-missing">入社日が未登録の人が <?php echo count($data['no_hire']); ?>人います。付与日を出せないので、ここには出ません。
                    <a href="<?php echo esc_url(add_query_arg(['page' => AdminListPage::MENU_SLUG, 'nohire' => 1], admin_url('admin.php'))); ?>">一覧で見る</a></p>
            <?php endif; ?>

            <p>付与日が来た人：<strong><?php echo $ready; ?>人</strong>　これから30日以内に付与日が来る人：<?php echo count($rows) - $ready; ?>人</p>

            <?php // 入力欄で Enter を押しても送らない（最初の行の［付与しないで記録］が押されたことになるのを防ぐ） ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                  onkeydown="if (event.key === 'Enter' && event.target.tagName === 'INPUT') { event.preventDefault(); }">
                <?php wp_nonce_field(self::ACTION); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <table class="widefat ims-pl-table">
                    <thead><tr>
                        <th class="check-column"><input type="checkbox" aria-label="付与日が来た人をすべて選ぶ"
                            onclick="document.querySelectorAll('.ims-pl-pick:not(:disabled)').forEach(c => c.checked = this.checked)"></th>
                        <th>社員番号</th><th>氏名</th><th>付与日</th><th>勤続</th><th>働く日数</th><th>確かめる期間</th>
                        <th>計算した日数</th><th>付与する日数</th><th>日数を変えた理由</th><th></th>
                    </tr></thead>
                    <tbody>
                    <?php if ($rows === []) : ?><tr><td colspan="11">付与を待っている人はいません。</td></tr><?php endif; ?>
                    <?php foreach ($rows as $r) :
                        $e   = $r['entry'];
                        $key = $r['key'];
                        $can = $e['ready'] && $e['problem'] === null;
                        $picked = $has_in ? in_array($key, (array) ($in['pick'] ?? []), true) : false;
                        ?>
                        <tr class="<?php echo esc_attr($e['ready'] ? ($e['overdue_days'] > 30 ? 'is-late' : 'is-ready') : 'is-upcoming'); ?>">
                            <th class="check-column"><input type="checkbox" class="ims-pl-pick" name="pick[]" value="<?php echo esc_attr($key); ?>" <?php checked($picked); ?> <?php disabled(!$can); ?> aria-label="<?php echo esc_attr($r['user']->display_name . 'に付与する'); ?>"></th>
                            <td><?php echo esc_html($r['code']); ?></td>
                            <td><a href="<?php echo esc_url(add_query_arg(['page' => AdminListPage::MENU_SLUG, 'user_id' => $r['user']->ID], admin_url('admin.php'))); ?>"><?php echo esc_html((string) $r['user']->display_name); ?></a>
                                <small><?php echo esc_html($r['org']); ?></small></td>
                            <td class="ims-pl-nowrap"><?php echo esc_html(self::date_label($e['date'])); ?><br>
                                <small><?php echo esc_html(self::when_label($e, $today)); ?></small></td>
                            <td class="ims-pl-nowrap"><?php echo esc_html(DueGrantCalculator::service_label((int) $e['service_months'])); ?></td>
                            <td><?php echo esc_html(self::workdays_label($e)); ?></td>
                            <td class="ims-pl-nowrap"><?php echo esc_html(self::date_label($e['check_from'])); ?>〜<br><?php echo esc_html(self::date_label($e['check_to'])); ?></td>
                            <td class="ims-pl-nowrap"><?php if ($e['calculated_days'] === null) : ?>—<?php else : ?><strong><?php echo (int) $e['calculated_days']; ?>日</strong><?php echo $e['proportional'] ? '<br><small>比例付与</small>' : ''; ?><?php endif; ?></td>
                            <?php if ($e['problem'] !== null) : ?>
                                <td colspan="2" class="ims-pl-problem"><?php echo esc_html((string) $e['problem']); ?></td>
                            <?php else : ?>
                                <td><input type="number" name="days[<?php echo esc_attr($key); ?>]" min="0.5" max="<?php echo DueGrantCalculator::MAX_DAYS; ?>" step="0.5" class="small-text"
                                    value="<?php echo esc_attr((string) ($in['days'][$key] ?? $e['calculated_days'])); ?>" <?php disabled(!$e['ready']); ?>> 日</td>
                                <td><input type="text" name="reason[<?php echo esc_attr($key); ?>]" maxlength="<?php echo DueGrantCalculator::MAX_TEXT; ?>" placeholder="変えたときだけ"
                                    value="<?php echo esc_attr((string) ($in['reason'][$key] ?? '')); ?>" <?php disabled(!$e['ready']); ?>></td>
                            <?php endif; ?>
                            <td>
                                <?php if ($e['ready']) : ?>
                                <details class="ims-pl-skip"<?php echo $open === $key ? ' open' : ''; ?>>
                                    <summary>今回は付与しない</summary>
                                    <input type="text" name="skip_reason[<?php echo esc_attr($key); ?>]" maxlength="<?php echo DueGrantCalculator::MAX_TEXT; ?>" placeholder="例：出勤率が8割に届かなかった"
                                        value="<?php echo esc_attr((string) ($in['skip_reason'][$key] ?? '')); ?>">
                                    <button type="submit" name="skip" value="<?php echo esc_attr($key); ?>" class="button button-small" formnovalidate
                                        onclick="return confirm('<?php echo esc_js($r['user']->display_name . 'さんの ' . self::date_label($e['date']) . ' の付与を「付与しない」として記録します。よろしいですか？'); ?>');">付与しないで記録</button>
                                </details>
                                <?php else : ?><small>付与日前</small><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($ready > 0) : ?>
                    <p class="ims-pl-actions"><button type="submit" name="op" value="grant" class="button button-primary"
                        onclick="return confirm('チェックした人に、入れた日数で付与します。出勤率は確かめましたか？');">チェックした人に付与する</button></p>
                <?php endif; ?>
            </form>
        </div>
        <?php
    }

    // ── 部品 ───────────────────────────────────────────────

    /** @param array<string, mixed> $e */
    private static function when_label(array $e, string $today): string
    {
        if (!$e['ready']) {
            $days = (int) round((strtotime($e['date'] . ' UTC') - strtotime($today . ' UTC')) / 86400);
            return 'あと' . $days . '日';
        }
        return $e['overdue_days'] > 0 ? $e['overdue_days'] . '日過ぎています' : '今日';
    }

    /** @param array<string, mixed> $e */
    private static function workdays_label(array $e): string
    {
        if ($e['annual_work_days'] !== null) {
            return '年' . $e['annual_work_days'] . '日';
        }
        if ($e['weekly_work_days'] === null) {
            return '未登録';
        }
        return '週' . $e['weekly_work_days'] . '日' . ($e['weekly_hours'] !== null ? '（週' . rtrim(rtrim(number_format((float) $e['weekly_hours'], 2, '.', ''), '0'), '.') . '時間）' : '');
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $errors
     * @return array<int, string>
     */
    private static function with_name(array $row, array $errors): array
    {
        $who = trim($row['code'] . ' ' . $row['user']->display_name) . '（' . self::date_label((string) $row['entry']['date']) . '）：';
        return array_map(static fn(string $e): string => $who . $e, $errors);
    }

    private static function date_label(string $date): string
    {
        $ts = strtotime($date);
        return $ts === false || $date === '' ? $date : date('Y年n月j日', $ts);
    }

    /**
     * @param array<int, string>   $errors
     * @param array<string, mixed> $input
     */
    private static function back(string $notice, array $errors = [], array $input = [], string $open = '', int $count = 0): never
    {
        if ($errors !== []) {
            set_transient(self::ERRORS . get_current_user_id(), ['errors' => $errors, 'input' => $input, 'open' => $open], 300);
        }
        $args = ['page' => self::MENU_SLUG, 'pl_notice' => $notice];
        if ($count > 0) {
            $args['n'] = $count;
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private static function guard(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }
}
