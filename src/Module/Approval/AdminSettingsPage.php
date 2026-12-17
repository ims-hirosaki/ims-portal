<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\User\Auth\AdminAuthSettingsPage;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 「ポータル設定 > 稟議の設定」画面（05 §5.5。⑥画面）。
 *
 * §5.5 は4ブロック（申請種別の管理・通知設定・領収書ファイルの保存先・カレンダー同期設定）を1画面に集約する。
 * 5e では「申請の種類」ブロックだけを置く。通知設定は 5i、保存先は 5m、カレンダーは 06 で同じ画面に足す。
 *
 * 申請の種類：一覧（ドラッグで並べ替え・名前の変更・使う/使わない）と「＋ 種類を追加」（§2.1）。
 * 種別は削除しない（過去の申請が参照するため）。
 * 権限：ims_manage_masters（hr_admin・administrator。§2.1「hr_admin / administrator が追加・無効化できる」）。
 */
final class AdminSettingsPage
{
    public const MENU_SLUG    = 'ims-approval-settings';
    private const CAP         = 'ims_manage_masters';
    private const NONCE_LIST  = 'ims_save_approval_types';
    private const NONCE_ADD   = 'ims_add_approval_type';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 13);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_' . self::NONCE_LIST, [self::class, 'handle_save_list']);
        add_action('admin_post_' . self::NONCE_ADD, [self::class, 'handle_add']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            AdminAuthSettingsPage::PARENT_SLUG, // 「ポータル設定」
            '稟議の設定',
            '稟議の設定',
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
        wp_enqueue_style('ims-approval-settings', IMS_PORTAL_URL . 'assets/css/approval-settings.css', ['ims-admin'], IMS_PORTAL_VERSION);
        wp_enqueue_script('ims-approval-settings', IMS_PORTAL_URL . 'assets/js/approval-settings.js', [], IMS_PORTAL_VERSION, true);
    }

    public static function handle_save_list(): void
    {
        self::guard();
        check_admin_referer(self::NONCE_LIST);

        $existing = array_column(RouteRepository::types(), 'id');
        $result = TypeEditCalculator::normalize_list(
            isset($_POST['order']) ? wp_unslash($_POST['order']) : [],
            isset($_POST['type_name']) ? wp_unslash($_POST['type_name']) : [],
            isset($_POST['is_active']) ? wp_unslash($_POST['is_active']) : [],
            $existing
        );
        if (!$result['ok']) {
            self::back('error', $result['message']);
        }
        self::back(TypeRepository::save_list($result['rows']) ? 'saved' : 'db_error');
    }

    public static function handle_add(): void
    {
        self::guard();
        check_admin_referer(self::NONCE_ADD);

        $result = TypeEditCalculator::normalize_new(
            isset($_POST['new_type_name']) ? wp_unslash($_POST['new_type_name']) : '',
            array_column(RouteRepository::types(), 'type_name')
        );
        if (!$result['ok']) {
            self::back('error', $result['message']);
        }
        self::back(TypeRepository::add($result['type_name']) !== null ? 'added' : 'db_error');
    }

    public static function render($unused = ''): void
    {
        self::guard();

        $types  = RouteRepository::types();
        $routes = RouteRepository::all_routes();
        $notice = sanitize_key($_GET['ims_notice'] ?? '');
        $error  = $notice === 'error' ? get_transient(self::error_key()) : false;
        if ($error !== false) {
            delete_transient(self::error_key());
        }
        $active_count = count(array_filter($types, static fn(array $t): bool => (bool) $t['is_active']));
        $can_routes   = current_user_can('ims_manage_system');
        ?>
        <div class="wrap ims-admin ims-ap-settings">
            <h1>稟議の設定</h1>

            <?php if ($notice === 'saved') : ?>
                <div class="notice notice-success is-dismissible"><p>申請の種類を保存しました。</p></div>
            <?php elseif ($notice === 'added') : ?>
                <div class="notice notice-success is-dismissible"><p>申請の種類を追加しました。<?php echo $can_routes ? '承認ルート設定で、だれが承認するかを決めてください。' : 'だれが承認するかは、システム管理者に承認ルートの設定を依頼してください。'; ?></p></div>
            <?php elseif ($notice === 'db_error') : ?>
                <div class="notice notice-error is-dismissible"><p>保存に失敗しました。もう一度お試しください。</p></div>
            <?php elseif (is_string($error)) : ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html($error); ?> 保存していません。</p></div>
            <?php endif; ?>

            <section class="ims-ap-block">
                <h2>申請の種類</h2>
                <p class="ims-note">
                    社員が申請画面で選べる申請の種類です。左端の「⠿」をドラッグすると並び順を変えられます（申請画面のプルダウンの順になります）。<br>
                    「使う」のチェックを外すと、社員はその種類を新しく申請できなくなります。提出済みの申請はそのまま審査を続けられます。<br>
                    種類は削除できません（過去の申請の記録を残すため）。使わなくなった種類はチェックを外してください。<br>
                    追加した種類は、「対象日・金額・内容」を書く共通の申請フォームになり、承認されても勤務表などには反映されません（記録のみ）。
                </p>

                <?php if ($active_count === 0 && $types !== []) : ?>
                    <p class="ims-ap-warn">使う申請の種類が1つもありません。このままでは、社員は申請できません。</p>
                <?php endif; ?>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field(self::NONCE_LIST); ?>
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::NONCE_LIST); ?>">
                    <table class="widefat ims-ap-types">
                        <thead>
                            <tr>
                                <th class="col-handle"><span class="screen-reader-text">並べ替え</span></th>
                                <th>名前</th>
                                <th class="col-code">内部コード</th>
                                <th class="col-route">承認ルート</th>
                                <th class="col-active">使う</th>
                            </tr>
                        </thead>
                        <tbody class="ims-ap-sortable">
                            <?php foreach ($types as $t) : ?>
                                <?php $steps = count($routes[$t['id']] ?? []); ?>
                                <tr class="<?php echo $t['is_active'] ? '' : 'ims-row-inactive'; ?>">
                                    <td class="col-handle"><span class="ims-ap-handle" title="ドラッグで並べ替え" aria-hidden="true">⠿</span>
                                        <input type="hidden" name="order[]" value="<?php echo esc_attr((string) $t['id']); ?>"></td>
                                    <td><input type="text" class="regular-text" name="type_name[<?php echo esc_attr((string) $t['id']); ?>]" value="<?php echo esc_attr($t['type_name']); ?>" maxlength="<?php echo esc_attr((string) TypeEditCalculator::NAME_MAX); ?>" required aria-label="名前">
                                        <?php if (!ApprovalTypeCatalog::is_builtin($t['type_code'])) : ?><span class="ims-sub">追加した種類（共通フォーム）</span><?php endif; ?></td>
                                    <td class="col-code"><code><?php echo esc_html($t['type_code']); ?></code></td>
                                    <td class="col-route"><?php echo $steps > 0 ? esc_html("{$steps} ステップ") : '<span class="ims-ap-warn">未設定（提出できません）</span>'; ?></td>
                                    <td class="col-active"><label><input type="checkbox" name="is_active[<?php echo esc_attr((string) $t['id']); ?>]" value="1" <?php checked((bool) $t['is_active']); ?>><span class="screen-reader-text">使う</span></label></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($types === []) : ?>
                                <tr><td colspan="5" class="ims-empty">申請の種類が登録されていません。</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                    <?php if ($can_routes) : ?>
                        <p class="ims-sub"><a href="<?php echo esc_url(admin_url('admin.php?page=' . AdminRoutesPage::MENU_SLUG)); ?>">承認ルート設定を開く</a></p>
                    <?php endif; ?>
                    <?php submit_button('申請の種類を保存'); ?>
                </form>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ims-ap-add-type">
                    <?php wp_nonce_field(self::NONCE_ADD); ?>
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::NONCE_ADD); ?>">
                    <label for="ims-new-type-name"><strong>＋ 種類を追加</strong></label>
                    <input type="text" id="ims-new-type-name" class="regular-text" name="new_type_name" maxlength="<?php echo esc_attr((string) TypeEditCalculator::NAME_MAX); ?>" placeholder="例：備品購入申請" required>
                    <button type="submit" class="button">追加する</button>
                </form>
            </section>
        </div>
        <?php
    }

    /** 処理のあと画面へ戻る（エラーの文面は一時保存して次の表示で出す）。 */
    private static function back(string $notice, ?string $message = null): void
    {
        if ($message !== null) {
            set_transient(self::error_key(), $message, 60);
        }
        wp_safe_redirect(add_query_arg(['ims_notice' => $notice], admin_url('admin.php?page=' . self::MENU_SLUG)));
        exit;
    }

    private static function error_key(): string
    {
        return 'ims_ap_settings_error_' . get_current_user_id();
    }

    private static function guard(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }
}
