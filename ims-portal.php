<?php
/**
 * Plugin Name:       IMS Hirosaki Portal
 * Plugin URI:        https://portal-site.labs-ims.com/
 * Description:       IMS Hirosaki 社内業務システム（グループウェア）。ユーザー管理・打刻・勤怠・交通費・稟議・Google Workspace 連携を統合するポータル基盤プラグイン。
 * Version: 0.10.97-phase5ab12
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            IMS Hirosaki
 * Text Domain:       ims-portal
 * Domain Path:       /languages
 *
 * ── アーキテクチャメモ（08_implementation_guidelines.md 準拠） ──
 * ・単一プラグイン・モジュラモノリス構成。業務ロジックはすべてこのプラグインに置き、テーマには依存しない。
 * ・FTP配布・ローカルDockerなしの運用のため、Composer install を前提にしない軽量オートローダーを使用する
 *   （PSR-4 相当：IMS\Foo\Bar → src/Foo/Bar.php）。
 * ・新モジュールは src/Module/ にディレクトリを1つ追加し、フックで自己登録するだけで core 無改修のまま載る。
 */

declare(strict_types=1);

// 直接アクセスを禁止
if (!defined('ABSPATH')) {
    exit;
}

// ── 定数 ──────────────────────────────────────────────
define( 'IMS_PORTAL_VERSION', '0.10.102-phase5ac4' ); // 5ac-4：在宅ワーク手当（日数×日額）を集計表・総支給額に出し、最終承認で固定する（03 §3.6）
define('IMS_PORTAL_DB_VERSION', 25); // スキーマ変更時にインクリメントする（08 §5.2）。v24→v25: wp_monthly_summary に snapshot_remote_allowance、wp_monthly_confirmation_cancellations に prev_snapshot_remote_allowance（在宅ワーク手当の記録）を列追加（既存テーブルへの列追加。dbDeltaで反映される）。v23→v24: 03モジュールに wp_ims_remote_allowance_rates（在宅ワーク手当の日額）を新規追加（新規テーブルのためdbDeltaで反映される）。v22→v23: wp_daily_attendance に remote_work（在宅の区分）を列追加（既存テーブルへの列追加。dbDeltaで反映される）。v21→v22: wp_businesses に text_color（事業の文字の色。NULL＝自動）を列追加（既存テーブルへの列追加。dbDeltaで反映される）。v20→v21: 01モジュールに wp_ims_travel_condition_history（交通費単価・通勤距離の変更履歴）を新規追加（新規テーブルのためdbDeltaで反映される）。v19→v20: 09モジュールに wp_ims_paid_leave_grants（有給の付与の記録）を新規追加（新規テーブルのためdbDeltaで反映される）。v18→v19: wp_user_allowances・wp_salary_history に voided_at・voided_by（履歴の取り消し）を列追加（既存テーブルへの列追加。dbDeltaで反映される）。v17→v18: 05モジュールに wp_expense_claims（経費精算・出張手当の事業別集計）を新規追加（新規テーブルのためdbDeltaで反映される）。v16→v17: wp_daily_attendance に overtime_approved・overtime_approved_minutes（05 の残業申請の決裁完了）を列追加（既存テーブルへの列追加。dbDeltaで反映される）。v15→v16: wp_approval_logs.action に 'submitted'（提出・再提出）を追加（既存列の型変更。dbDeltaで反映される）。v14→v15: 05モジュールに wp_approval_types・wp_approval_routes・wp_approvals・wp_approval_meta・wp_approval_logs を新規追加（新規テーブルのためdbDeltaで反映される）。v13→v14: wp_monthly_summary に snapshot_travel（04の事業別集計のスナップショット）、wp_travel_expenses に commute_leg（往路・復路の区別）を列追加（既存テーブルへの列追加。dbDeltaで反映される）。v12→v13: 04モジュールに wp_travel_expenses・wp_gasoline_price_history を新規追加（新規テーブルのためdbDeltaで反映される）。v11→v12: 03モジュールに wp_monthly_confirmation_cancellations（確定の取り消し記録）を新規追加（新規テーブルのためdbDeltaで反映される）
define('IMS_PORTAL_FILE', __FILE__);
define('IMS_PORTAL_DIR', plugin_dir_path(__FILE__));
define('IMS_PORTAL_URL', plugin_dir_url(__FILE__));
define('IMS_PORTAL_TEXT_DOMAIN', 'ims-portal');

// ── 軽量オートローダー（IMS\ 名前空間 → src/ ディレクトリ） ──────
spl_autoload_register(static function (string $class): void {
    $prefix = 'IMS\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = IMS_PORTAL_DIR . 'src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_readable($path)) {
        require $path;
    }
});

use IMS\Core\Installer;
use IMS\Core\Roles;
use IMS\Core\Router;
use IMS\Core\AuthGuard;
use IMS\Core\AdminMenuCleaner;
use IMS\Core\Assets;
use IMS\Core\TileRegistry;
use IMS\Core\SummaryAggregator;
use IMS\Core\EnvironmentCheck;
use IMS\Core\DashboardPage;

/**
 * プラグイン全体のブートストラップ。
 * 各 Core クラスと各モジュールの Bootstrap を初期化する。
 */
final class IMS_Portal_Plugin
{
    private static ?self $instance = null;

    /** boot() を実行済みか（有効化時と plugins_loaded で二重に初期化しないため）。 */
    private bool $booted = false;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->register_activation_hooks();
        add_action('plugins_loaded', [$this, 'boot']);
    }

    private function register_activation_hooks(): void
    {
        register_activation_hook(IMS_PORTAL_FILE, [$this, 'activate']);
        register_deactivation_hook(IMS_PORTAL_FILE, [Installer::class, 'deactivate']);
    }

    /**
     * 有効化フック。先に boot() でモジュールを初期化してから Installer::activate() を呼ぶ。
     *
     * 有効化の処理は plugins_loaded より後（プラグインを読み込んだその場）で走るため、そのままだと
     * boot() が一度も実行されず、各モジュールの ims_register_schema フィルタが未登録のまま
     * Installer が動く。その結果、テーブルが1つも作られないのに ims_db_version だけが最新になり、
     * 以後 maybe_upgrade() も走らなくなっていた（新規有効化・無効化→再有効化で発生。実機相当の環境で確認）。
     */
    public function activate(): void
    {
        $this->boot();
        Installer::activate();
    }

    /**
     * 本体の初期化。plugins_loaded で全モジュールがロード済みの状態にする。
     * 有効化時にも呼ばれるため、同じリクエスト内では1回だけ実行する。
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        load_plugin_textdomain(IMS_PORTAL_TEXT_DOMAIN, false, dirname(plugin_basename(IMS_PORTAL_FILE)) . '/languages');

        // ── Core（土台）の初期化 ──
        Roles::init();
        Router::init();
        AuthGuard::init();
        AdminMenuCleaner::init();
        Assets::init();
        TileRegistry::init();
        SummaryAggregator::init();
        EnvironmentCheck::init();

        // 有効化後・スキーマバージョン差分チェック（本番へFTPで上書きデプロイした際の追従用）
        add_action('admin_init', [Installer::class, 'maybe_upgrade']);

        // ── Phase 0 確認用プレースホルダー ──
        // DashboardPage は 00 基盤の一部として残る（タイル自体は各モジュールが登録する）。
        // ログイン画面は 1c で Module\User\Auth\LoginPage に置き換わった。
        DashboardPage::init();

        // ── 各モジュールの自己登録 ──
        // 今後 src/Module/Xxx/Bootstrap.php をここに追加していく。
        \IMS\Module\User\Bootstrap::init();   // 01_user_management
        \IMS\Module\Timecard\Bootstrap::init();
        \IMS\Module\Attendance\Bootstrap::init(); // 03_attendance_management（3a：骨格）
        \IMS\Module\Travel\Bootstrap::init();     // 04_travel_expenses（4a：土台のみ）
        \IMS\Module\Approval\Bootstrap::init();   // 05_approval_workflow（5b：テーブルと初期データ）
        \IMS\Module\PaidLeave\Bootstrap::init();  // 09_paid_leave（5z-2：骨格と設定画面）
        do_action('ims_portal_modules_loaded');
    }
}

IMS_Portal_Plugin::instance();
