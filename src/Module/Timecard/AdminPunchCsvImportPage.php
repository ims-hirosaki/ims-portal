<?php

declare(strict_types=1);

namespace IMS\Module\Timecard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 勤怠管理 > 勤怠のCSV取り込み（テスト用）。テスト期間中だけの臨時機能（02 §4.3 の実装メモ）。
 *
 * アップロード → PunchCsvImporter で保存 → 結果を transient に置いて同じ画面へ戻す（PRG）。
 * テスト期間が終わったら、Bootstrap の init 1行とこのクラス・PunchCsvImporter・PunchCsvCalculator を外す。
 */
final class AdminPunchCsvImportPage
{
    private const CAP    = 'ims_manage_users';
    public const SLUG    = 'ims-timecard-csv-import';
    public const ACTION  = 'ims_timecard_csv_import';
    public const REALLOCATE_ACTION = 'ims_timecard_csv_reallocate';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 21); // 打刻ログ照会（20）の後
        add_action('admin_post_' . self::ACTION, [self::class, 'handle_import']);
        add_action('admin_post_' . self::REALLOCATE_ACTION, [self::class, 'handle_reallocate']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            \IMS\Module\Attendance\AdminMenu::ATTENDANCE_PARENT, // 「勤怠管理」（00 §4.4）
            '勤怠のCSV取り込み（テスト用）',
            '勤怠のCSV取り込み（テスト用）',
            self::CAP,
            self::SLUG,
            [self::class, 'render']
        );
    }

    public static function enqueue($hook): void
    {
        if (!is_string($hook) || !str_contains($hook, self::SLUG)) {
            return;
        }
        wp_enqueue_style('ims-portal-tokens', IMS_PORTAL_URL . 'assets/css/ims-tokens.css', [], IMS_PORTAL_VERSION);
        wp_enqueue_style('ims-admin', IMS_PORTAL_URL . 'assets/css/admin.css', ['ims-portal-tokens'], IMS_PORTAL_VERSION);
    }

    public static function handle_import(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);

        $file = $_FILES['ims_punch_csv'] ?? null;
        if (!is_array($file) || empty($file['tmp_name']) || !is_uploaded_file((string) $file['tmp_name'])) {
            $result = ['fatal' => 'CSVファイルが選ばれていません。'];
        } else {
            $result = PunchCsvImporter::import((string) $file['tmp_name']);
        }

        set_transient(self::result_key(), $result, 300);
        wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
        exit;
    }

    /** 取り込み済みの日の事業別時間を割り当て直す（5t-2） */
    public static function handle_reallocate(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
        check_admin_referer(self::REALLOCATE_ACTION);

        set_transient(self::result_key(), ['reallocate' => PunchCsvImporter::reallocate_imported_days()], 300);
        wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
        exit;
    }

    private static function result_key(): string
    {
        return 'ims_punch_csv_import_result_' . get_current_user_id();
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'));
        }

        $result = get_transient(self::result_key());
        if ($result !== false) {
            delete_transient(self::result_key());
        }
        ?>
        <div class="wrap ims-admin">
            <h1>勤怠のCSV取り込み（テスト用）</h1>

            <div class="notice notice-warning inline"><p>
                <strong>テスト期間中だけの臨時の機能です。</strong>
                過去の日の打刻をまとめて登録します。本番の運用では使わないでください。
            </p></div>

            <?php if (is_array($result)) { self::render_result($result); } ?>

            <div class="ims-card" style="max-width:820px;">
                <h2>CSVファイルを選ぶ</h2>
                <p class="ims-sub">
                    1行に1人の1日分を書きます。文字コードは UTF-8（Excel なら「CSV UTF-8（コンマ区切り）」で保存）。<br>
                    その日にすでに打刻がある場合は、その行は取り込みません（上書きはしません）。
                </p>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                    <?php wp_nonce_field(self::ACTION); ?>
                    <p><input type="file" name="ims_punch_csv" accept=".csv,text/csv" required></p>
                    <p><button type="submit" class="button button-primary">取り込む</button></p>
                </form>
            </div>

            <div class="ims-card" style="max-width:820px;">
                <h2>列の形式（A〜F の6列）</h2>
                <table class="wp-list-table widefat fixed striped">
                    <thead><tr><th style="width:60px;">列</th><th style="width:140px;">項目</th><th>書き方</th></tr></thead>
                    <tbody>
                        <tr><td>A</td><td>社員番号</td><td>社員一覧の社員番号（必須）</td></tr>
                        <tr><td>B</td><td>日付</td><td>2026-11-04 または 2026/11/4（必須）。今日より前の日付だけ</td></tr>
                        <tr><td>C</td><td>出勤</td><td>9:00 の形（必須）</td></tr>
                        <tr><td>D</td><td>退勤</td><td>18:00 の形（必須）。出勤より前の時刻なら翌日の退勤（夜勤）</td></tr>
                        <tr><td>E</td><td>休憩開始</td><td>12:00 の形。休憩が無い日は空欄</td></tr>
                        <tr><td>F</td><td>休憩終了</td><td>13:00 の形。休憩開始と両方書くか、両方空欄</td></tr>
                    </tbody>
                </table>
                <p class="ims-sub">
                    1行目に「社員番号,日付,出勤,退勤,休憩開始,休憩終了」の見出しがあっても構いません。
                    取り込んだ打刻には、見分けるための目印「<?php echo esc_html(PunchCsvCalculator::NOTE); ?>」をデータに残します（画面には出ません）。
                    勤務表・交通費（通勤）も自動で計算し直します。
                    デフォルト事業が設定された社員は、事業別時間もデフォルト事業で自動で割り当てます。
                    締め済み・提出済みの月度には取り込めません。
                </p>
            </div>

            <div class="ims-card" style="max-width:820px;">
                <h2>取り込み済みの日に事業別時間を割り当てる</h2>
                <p class="ims-sub">
                    このページで取り込んだ日について、事業別時間をデフォルト事業で割り当てます。
                    事業別時間の自動割り当てが入る前に取り込んだ日や、後からデフォルト事業を設定した社員の日に使います。<br>
                    手で入力した日・すでに割り当て済みの日・提出済みの月度・デフォルト事業が未設定の社員は変わりません。
                    何度押しても同じ結果になります。
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::REALLOCATE_ACTION); ?>">
                    <?php wp_nonce_field(self::REALLOCATE_ACTION); ?>
                    <p><button type="submit" class="button">事業別時間を割り当てる</button></p>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function render_result(array $result): void
    {
        if (isset($result['reallocate']) && is_array($result['reallocate'])) {
            $r = $result['reallocate'];
            echo '<div class="notice notice-success"><p><strong>事業別時間の割り当て</strong>：'
                . esc_html(sprintf('取り込み済みの %d 日分を確認し、%d 日分を割り当てました。', (int) $r['days'], (int) $r['assigned']))
                . '</p>';
            if (!empty($r['no_default_codes'])) {
                echo '<p>' . esc_html('デフォルト事業が未設定のため割り当てなかった社員（社員番号）：' . implode('、', (array) $r['no_default_codes'])) . '<br>'
                    . esc_html('社員の編集画面でデフォルト事業を設定してから、もう一度押してください。') . '</p>';
            }
            echo '</div>';
            return;
        }
        if (!empty($result['fatal'])) {
            echo '<div class="notice notice-error"><p>' . esc_html((string) $result['fatal']) . '</p></div>';
            return;
        }
        $errors = (array) ($result['errors'] ?? []);
        $class  = $errors === [] ? 'notice-success' : 'notice-warning';
        echo '<div class="notice ' . esc_attr($class) . '"><p><strong>取り込み結果</strong>：'
            . esc_html(sprintf(
                '%d 行のうち %d 日分を取り込みました。取り込めなかった行は %d 行です。',
                (int) ($result['total'] ?? 0),
                (int) ($result['imported'] ?? 0),
                count($errors)
            ))
            . '</p></div>';

        if ($errors === []) {
            return;
        }
        echo '<div class="ims-card" style="max-width:820px;"><h2>取り込めなかった行</h2>';
        echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th style="width:70px;">行</th><th style="width:140px;">社員番号</th><th>理由</th></tr></thead><tbody>';
        foreach ($errors as $e) {
            echo '<tr><td>' . esc_html((string) $e['line']) . '</td><td>' . esc_html((string) $e['code']) . '</td><td>'
                . esc_html(implode(' / ', (array) $e['messages'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
