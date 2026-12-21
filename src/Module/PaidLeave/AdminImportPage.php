<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

use IMS\Module\User\Csv\CsvImporter;
use IMS\Module\User\EmployeeRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 「有給管理 > 残日数の取り込み」画面（09 §5.4）。
 *
 * 管理を始めた日の時点の残日数を CSV で取り込む。ファイルを選ぶ → 確認画面（取り込める行とエラーの行）→［取り込む］の2段階。
 * 取り込んだ行は種別 opening（移行時の残日数）として保存する。エラーの行は取り込まない。
 * 権限：ims_manage_users（hr_admin・administrator）。
 */
final class AdminImportPage
{
    public const MENU_SLUG  = 'ims-paid-leave-import';
    private const CAP       = 'ims_manage_users';
    private const PREVIEW   = 'ims_paid_leave_import_preview';
    private const COMMIT    = 'ims_paid_leave_import_commit';
    private const CANCEL    = 'ims_paid_leave_import_cancel';
    private const STORE     = 'ims_paid_leave_import_';
    private const MAX_BYTES = 1048576;

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 10);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_' . self::PREVIEW, [self::class, 'handle_preview']);
        add_action('admin_post_' . self::COMMIT, [self::class, 'handle_commit']);
        add_action('admin_post_' . self::CANCEL, [self::class, 'handle_cancel']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(AdminSettingsPage::MENU_SLUG, '残日数の取り込み', '残日数の取り込み', self::CAP, self::MENU_SLUG, [self::class, 'render']);
    }

    public static function enqueue(string $hook): void
    {
        if (!str_contains($hook, self::MENU_SLUG)) {
            return;
        }
        wp_enqueue_style('ims-portal-tokens', IMS_PORTAL_URL . 'assets/css/ims-tokens.css', [], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-admin', IMS_PORTAL_URL . 'assets/css/admin.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-paid-leave-import', IMS_PORTAL_URL . 'assets/css/paid-leave-import.css', ['ims-admin'], IMS_PORTAL_VERSION);
    }

    // ── 処理 ───────────────────────────────────────────────

    public static function handle_preview(): void
    {
        self::guard();
        check_admin_referer(self::PREVIEW);

        $start = (string) PaidLeaveSettings::get()['start_date'];
        if ($start === '') {
            self::back(['ims_notice' => 'no_start']);
        }
        $file = $_FILES['csv'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            self::back(['ims_notice' => 'no_file']);
        }
        if ((int) $file['size'] > self::MAX_BYTES) {
            self::back(['ims_notice' => 'too_large']);
        }
        $raw  = (string) file_get_contents((string) $file['tmp_name']);
        $rows = CsvImporter::parse_csv($raw);
        if ($rows === []) {
            self::back(['ims_notice' => 'empty']);
        }

        $code_to_uid = [];
        foreach ($rows as $cells) {
            $code = trim((string) ($cells[0] ?? ''));
            if ($code !== '' && !isset($code_to_uid[$code])) {
                $uid = EmployeeRepository::user_id_by_employee_code($code);
                if ($uid !== null) {
                    $code_to_uid[$code] = $uid;
                }
            }
        }
        $result = OpeningImportCalculator::check($rows, $code_to_uid, $start, GrantRepository::active_opening_keys(array_values($code_to_uid)));
        $result['file']  = sanitize_file_name((string) ($file['name'] ?? ''));
        $result['start'] = $start;
        set_transient(self::STORE . get_current_user_id(), $result, 30 * MINUTE_IN_SECONDS);

        self::back(['step' => 'preview']);
    }

    public static function handle_commit(): void
    {
        self::guard();
        check_admin_referer(self::COMMIT);

        $key   = self::STORE . get_current_user_id();
        $saved = get_transient($key);
        delete_transient($key);
        if (!is_array($saved) || empty($saved['ok'])) {
            self::back(['ims_notice' => 'expired']);
        }
        if ((string) ($saved['start'] ?? '') !== (string) PaidLeaveSettings::get()['start_date']) {
            self::back(['ims_notice' => 'start_changed']); // 確認のあとで管理を始めた日が変わった
        }

        // 確認のあとで別の人が同じ分を取り込んでいないか、もう一度確かめる
        $existing = array_flip(GrantRepository::active_opening_keys(array_column($saved['ok'], 'user_id')));
        $rows     = array_values(array_filter($saved['ok'], static fn(array $r): bool => !isset($existing[$r['user_id'] . '|' . $r['grant_date']])));
        $skipped  = count($saved['ok']) - count($rows);

        $done = $rows === [] ? 0 : GrantRepository::insert_openings($rows, get_current_user_id(), current_time('mysql'));
        if (is_wp_error($done)) {
            self::back(['ims_notice' => 'failed']);
        }
        self::back(['ims_notice' => 'imported', 'count' => (int) $done, 'skipped' => $skipped]);
    }

    public static function handle_cancel(): void
    {
        self::guard();
        check_admin_referer(self::CANCEL);
        delete_transient(self::STORE . get_current_user_id());
        self::back([]);
    }

    // ── 描画 ───────────────────────────────────────────────

    public static function render(): void
    {
        self::guard();

        $settings = PaidLeaveSettings::get();
        $start    = (string) $settings['start_date'];
        $step     = sanitize_key($_GET['step'] ?? '');
        $preview  = $step === 'preview' ? get_transient(self::STORE . get_current_user_id()) : null;
        ?>
        <div class="wrap ims-admin ims-pl-import">
            <h1>残日数の取り込み</h1>
            <?php self::render_notice(); ?>

            <?php if ($start === '') : ?>
                <div class="notice notice-warning"><p>
                    先に「<a href="<?php echo esc_url(admin_url('admin.php?page=' . AdminSettingsPage::MENU_SLUG)); ?>">設定</a>」で
                    <strong>管理を始めた日</strong>を入れてください。その日の時点で残っている有給を取り込みます。
                </p></div>
            <?php elseif (is_array($preview)) : ?>
                <?php self::render_preview($preview); ?>
            <?php else : ?>
                <?php self::render_upload($start); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_upload(string $start): void
    {
        ?>
        <p class="ims-note">
            ポータルで有給を管理し始める日（<strong><?php echo esc_html(self::date_label($start)); ?></strong>）の時点で、
            社員ごとに残っている有給を取り込みます。付与日ごとに1行ずつ入れてください（繰り越した分と今年の分があれば2行）。
            この日より前に取った有給は、残日数の計算に数えません。
        </p>

        <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ims-pl-upload">
            <?php wp_nonce_field(self::PREVIEW); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::PREVIEW); ?>">
            <p><input type="file" name="csv" accept=".csv,text/csv" required></p>
            <p><button type="submit" class="button button-primary">内容を確認する</button>
                <span class="description">まだ取り込みません。次の画面で内容を確かめてから取り込みます。</span></p>
        </form>

        <h2>ファイルの形</h2>
        <table class="widefat striped ims-pl-columns">
            <thead><tr><th>列</th><th>項目</th><th>入れ方</th></tr></thead>
            <tbody>
                <tr><td>A</td><td>社員番号</td><td>必須。社員管理の社員番号</td></tr>
                <tr><td>B</td><td>付与日</td><td>必須。その有給を付与した日（「2025-04-01」または「2025/4/1」）。管理を始めた日より後の日は入れられません</td></tr>
                <tr><td>C</td><td>残っている日数</td><td>管理を始めた日の時点で残っている日数（0.5 刻み）</td></tr>
                <tr><td>D</td><td>端数の時間</td><td>時間休で使った残りの端数があれば、その時間（0〜23）。無ければ空欄</td></tr>
                <tr><td>E</td><td>有効期限</td><td>空欄なら付与日から2年（例：2025-04-01 付与 → 2027-03-31 まで）</td></tr>
            </tbody>
        </table>
        <p class="description">1行目に見出し（社員番号,付与日,残っている日数,端数の時間,有効期限）があってもかまいません。文字コードは UTF-8（Excel の「CSV UTF-8」）。</p>
        <pre class="ims-pl-sample">社員番号,付与日,残っている日数,端数の時間,有効期限
1001,2025/4/1,3,5,
1001,2026/4/1,11,,</pre>
        <?php
    }

    /** @param array<string, mixed> $p */
    private static function render_preview(array $p): void
    {
        $ok     = (array) ($p['ok'] ?? []);
        $errors = (array) ($p['errors'] ?? []);
        ?>
        <p class="ims-note">
            ファイル「<?php echo esc_html((string) ($p['file'] ?? '')); ?>」の内容です。<strong>まだ取り込んでいません。</strong>
            取り込める行 <strong><?php echo count($ok); ?>件</strong>・エラーの行 <strong><?php echo count($errors); ?>件</strong>。
            エラーの行は取り込みません（直したファイルで、あとからもう一度取り込めます）。
        </p>

        <?php if ($errors !== []) : ?>
            <h2>エラーの行（取り込みません）</h2>
            <table class="widefat striped ims-pl-errors">
                <thead><tr><th>行</th><th>社員番号</th><th>理由</th></tr></thead>
                <tbody>
                    <?php foreach ($errors as $e) : ?>
                        <tr>
                            <td><?php echo (int) $e['line']; ?></td>
                            <td><?php echo esc_html((string) $e['code']); ?></td>
                            <td><?php echo esc_html(implode(' ', (array) $e['messages'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($ok !== []) : ?>
            <h2>取り込む行</h2>
            <table class="widefat striped ims-pl-ok">
                <thead><tr><th>行</th><th>社員番号</th><th>氏名</th><th>付与日</th><th>残り</th><th>有効期限</th></tr></thead>
                <tbody>
                    <?php foreach ($ok as $r) :
                        $user = get_userdata((int) $r['user_id']);
                        ?>
                        <tr>
                            <td><?php echo (int) $r['line']; ?></td>
                            <td><?php echo esc_html((string) $r['code']); ?></td>
                            <td><?php echo esc_html($user ? (string) $user->display_name : ''); ?></td>
                            <td><?php echo esc_html(self::date_label((string) $r['grant_date'])); ?></td>
                            <td><?php echo esc_html(self::amount_label((float) $r['granted_days'], (int) $r['granted_hours'])); ?></td>
                            <td><?php echo esc_html(self::date_label((string) $r['expires_on'])); ?>まで</td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <div class="ims-pl-actions">
            <?php if ($ok !== []) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field(self::COMMIT); ?>
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::COMMIT); ?>">
                    <button type="submit" class="button button-primary"><?php echo esc_html(count($ok)); ?>件を取り込む</button>
                </form>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::CANCEL); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::CANCEL); ?>">
                <button type="submit" class="button">やめる（ファイルを選び直す）</button>
            </form>
        </div>
        <?php
    }

    private static function render_notice(): void
    {
        $notice = sanitize_key($_GET['ims_notice'] ?? '');
        $messages = [
            'no_start'      => ['error', '管理を始めた日が設定されていないため、取り込めません。'],
            'no_file'       => ['error', 'ファイルを選んでください。'],
            'too_large'     => ['error', 'ファイルが大きすぎます（1MB まで）。'],
            'empty'         => ['error', 'ファイルに行がありません。'],
            'expired'       => ['error', '確認してから時間がたったため、取り込みませんでした。もう一度ファイルを選んでください。'],
            'start_changed' => ['error', '確認のあとで管理を始めた日が変わったため、取り込みませんでした。もう一度ファイルを選んでください。'],
            'failed'        => ['error', '保存の途中で失敗したため、取り込みを取りやめました（1件も保存していません）。'],
        ];
        if ($notice === 'imported') {
            $count   = (int) ($_GET['count'] ?? 0);
            $skipped = (int) ($_GET['skipped'] ?? 0);
            $text    = sprintf('%d件を取り込みました。', $count);
            if ($skipped > 0) {
                $text .= sprintf('%d件は、確認のあとで同じ分がすでに取り込まれていたため、取り込みませんでした。', $skipped);
            }
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($text) . '</p></div>';
            return;
        }
        if (isset($messages[$notice])) {
            [$type, $text] = $messages[$notice];
            echo '<div class="notice notice-' . esc_attr($type) . '"><p>' . esc_html($text) . '</p></div>';
        }
    }

    // ── 部品 ───────────────────────────────────────────────

    private static function amount_label(float $days, int $hours): string
    {
        $d = rtrim(rtrim(number_format($days, 1, '.', ''), '0'), '.');
        if ($hours > 0) {
            return ($days > 0 ? $d . '日と' : '') . $hours . '時間';
        }
        return $d . '日';
    }

    private static function date_label(string $date): string
    {
        $ts = strtotime($date);
        return $ts === false ? $date : date('Y年n月j日', $ts);
    }

    /** @param array<string, mixed> $args */
    private static function back(array $args): void
    {
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php?page=' . self::MENU_SLUG)));
        exit;
    }

    private static function guard(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }
}
