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
 * 「社員管理 > 承認ルート設定」画面（05 §5.4・§2.2。⑤画面）。
 *
 * ・申請種別ごとにカードを出し、承認ステップを縦に並べる。ステップの追加・削除は JS（assets/js/approval-routes.js）。
 * ・カードのヘッダーで、その申請種別を使う／使わないを切り替える（§5.4）。
 * ・保存はカードごと（その種別のルートを入れ直す。RouteRepository::save）。
 * ・ルートを変えても提出済みの申請には影響しない（提出時に承認者を固定するため。§8.2）。
 * 権限：ims_manage_system（administrator のみ。§2.2）。
 */
final class AdminRoutesPage
{
    public const MENU_SLUG = 'ims-approval-routes';
    private const CAP      = 'ims_manage_system';
    private const NONCE    = 'ims_save_approval_route';
    private const ACTION   = 'ims_save_approval_route';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 12);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle_save']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            AdminUserListPage::PARENT_SLUG, // 「社員管理」
            '承認ルート設定',
            '承認ルート設定',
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
        wp_enqueue_style('ims-approval-routes', IMS_PORTAL_URL . 'assets/css/approval-routes.css', ['ims-admin'], IMS_PORTAL_VERSION);
        wp_enqueue_script('ims-approval-routes', IMS_PORTAL_URL . 'assets/js/approval-routes.js', [], IMS_PORTAL_VERSION, true);
    }

    /**
     * 「特定の人を指名」で選べる人：01 の確認者候補（承認者・人事・管理者）のうち在籍中の人。
     *
     * @return array<int, string> ユーザーID => 表示名
     */
    public static function selectable_users(): array
    {
        $users = [];
        foreach (EmployeeRepository::first_approver_candidates() as $u) {
            if (UserRepository::is_retired((int) $u->ID)) {
                continue;
            }
            $code = UserRepository::get_employee_code((int) $u->ID);
            $users[(int) $u->ID] = $u->display_name . ($code !== '' ? "（{$code}）" : '');
        }
        return $users;
    }

    public static function handle_save(): void
    {
        self::guard();
        check_admin_referer(self::NONCE);

        $type_id = (int) ($_POST['approval_type_id'] ?? 0);
        $back    = admin_url('admin.php?page=' . self::MENU_SLUG);
        if ($type_id <= 0 || !RouteRepository::type_exists($type_id)) {
            wp_safe_redirect(add_query_arg(['ims_notice' => 'invalid_type'], $back));
            exit;
        }

        $selectable = self::selectable_users();
        $result = RouteEditCalculator::normalize(
            isset($_POST['approver_type']) ? wp_unslash($_POST['approver_type']) : [],
            isset($_POST['approver_user_id']) ? wp_unslash($_POST['approver_user_id']) : [],
            static fn(int $id): bool => isset($selectable[$id])
        );
        if (!$result['ok']) {
            set_transient(self::error_key(), ['type_id' => $type_id, 'message' => $result['message']], 60);
            wp_safe_redirect(add_query_arg(['ims_notice' => 'error'], $back) . '#ims-route-' . $type_id);
            exit;
        }

        $saved = RouteRepository::save($type_id, $result['steps'], !empty($_POST['is_active']));
        wp_safe_redirect(add_query_arg(['ims_notice' => $saved ? 'saved' : 'db_error', 'type' => $type_id], $back) . '#ims-route-' . $type_id);
        exit;
    }

    public static function render($unused = ''): void
    {
        self::guard();

        $types      = RouteRepository::types();
        $routes     = RouteRepository::all_routes();
        $selectable = self::selectable_users();
        $notice     = sanitize_key($_GET['ims_notice'] ?? '');
        $error      = $notice === 'error' ? get_transient(self::error_key()) : false;
        if ($error !== false) {
            delete_transient(self::error_key());
        }
        ?>
        <div class="wrap ims-admin ims-ap-routes">
            <h1>承認ルート設定</h1>

            <?php if ($notice === 'saved') : ?>
                <div class="notice notice-success is-dismissible"><p>承認ルートを保存しました。</p></div>
            <?php elseif ($notice === 'db_error') : ?>
                <div class="notice notice-error is-dismissible"><p>保存に失敗しました。もう一度お試しください。</p></div>
            <?php elseif ($notice === 'invalid_type') : ?>
                <div class="notice notice-error is-dismissible"><p>申請の種類が見つかりません。</p></div>
            <?php elseif (is_array($error)) : ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html(self::type_name($types, (int) $error['type_id']) . '：' . $error['message']); ?> 保存していません。</p></div>
            <?php endif; ?>

            <p class="ims-note">
                申請の種類ごとに、だれがどの順番で承認するかを決めます。上のステップから順に承認が進み、最後のステップの承認で決裁完了になります。<br>
                「申請者の確認者」「申請者の最終管理者」は、社員ごとの設定（社員の編集画面の「確認者」「最終承認者」）から自動で決まります。<br>
                <strong>🔒 ルートを変更しても、すでに提出された申請には影響しません（提出した時点の承認者のまま進みます）。</strong><br>
                申請者本人が承認者になるステップは、自動で飛ばします。承認ルートが1つも無い申請の種類は、社員が提出できません。
            </p>

            <?php if ($types === []) : ?>
                <p class="ims-empty">申請の種類が登録されていません。</p>
            <?php endif; ?>

            <?php foreach ($types as $type) : ?>
                <?php self::render_card($type, $routes[$type['id']] ?? [], $selectable); ?>
            <?php endforeach; ?>

            <template id="ims-ap-step-template">
                <?php self::render_step(0, ApprovalRouteResolver::FIRST_APPROVER, null, $selectable); ?>
            </template>
        </div>
        <?php
    }

    /**
     * @param array{id:int, type_code:string, type_name:string, is_active:int} $type
     * @param array<int, array{step_order:int, approver_type:string, approver_user_id:?int}> $steps
     * @param array<int, string> $selectable
     */
    private static function render_card(array $type, array $steps, array $selectable): void
    {
        $id = (int) $type['id'];
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ims-ap-card<?php echo $type['is_active'] ? '' : ' is-inactive'; ?>" id="ims-route-<?php echo esc_attr((string) $id); ?>">
            <?php wp_nonce_field(self::NONCE); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <input type="hidden" name="approval_type_id" value="<?php echo esc_attr((string) $id); ?>">

            <div class="ims-ap-card-head">
                <h2><?php echo esc_html($type['type_name']); ?> <code><?php echo esc_html($type['type_code']); ?></code></h2>
                <label class="ims-ap-toggle">
                    <input type="checkbox" name="is_active" value="1" <?php checked((bool) $type['is_active']); ?>>
                    この申請を使う
                </label>
            </div>

            <ol class="ims-ap-steps" data-max="<?php echo esc_attr((string) RouteEditCalculator::MAX_STEPS); ?>">
                <?php foreach ($steps as $i => $s) : ?>
                    <?php self::render_step($i + 1, $s['approver_type'], $s['approver_user_id'], $selectable); ?>
                <?php endforeach; ?>
            </ol>

            <p class="ims-ap-empty"<?php echo $steps === [] ? '' : ' hidden'; ?>>承認ステップがありません。このままでは、社員はこの申請を提出できません。</p>

            <div class="ims-ap-card-actions">
                <button type="button" class="button ims-ap-add">＋ ステップを追加</button>
                <button type="submit" class="button button-primary">この申請のルートを保存</button>
            </div>
        </form>
        <?php
    }

    /**
     * ステップカード1つ。$n=0 は JS の雛形（番号は JS が振り直す）。
     *
     * @param array<int, string> $selectable
     */
    private static function render_step(int $n, string $type, ?int $user_id, array $selectable): void
    {
        $is_specific = $type === ApprovalRouteResolver::SPECIFIC_USER;
        $missing     = $is_specific && $user_id !== null && !isset($selectable[$user_id]);
        ?>
        <li class="ims-ap-step">
            <span class="ims-ap-step-no">ステップ <span class="ims-ap-step-num"><?php echo esc_html((string) $n); ?></span></span>
            <label class="screen-reader-text">承認者の種類</label>
            <select name="approver_type[]" class="ims-ap-type">
                <?php foreach (RouteEditCalculator::TYPE_LABELS as $value => $label) : ?>
                    <option value="<?php echo esc_attr($value); ?>" <?php selected($type, $value); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <select name="approver_user_id[]" class="ims-ap-user"<?php echo $is_specific ? '' : ' hidden'; ?>>
                <option value="">指名する人を選ぶ</option>
                <?php if ($missing) : ?>
                    <option value="<?php echo esc_attr((string) $user_id); ?>" selected><?php echo esc_html(self::user_label((int) $user_id)); ?>（指名できません）</option>
                <?php endif; ?>
                <?php foreach ($selectable as $uid => $label) : ?>
                    <option value="<?php echo esc_attr((string) $uid); ?>" <?php selected($user_id, $uid); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <span class="ims-ap-auto"<?php echo $is_specific ? ' hidden' : ''; ?>><span class="ims-chip ims-chip-on">自動参照</span> 提出したときの社員の設定から決まります</span>
            <button type="button" class="button-link ims-ap-remove">削除</button>
            <?php if ($missing) : ?>
                <span class="ims-ap-warn">指名されている人が退職したか、承認の権限がありません。別の人を選び直してください。</span>
            <?php endif; ?>
        </li>
        <?php
    }

    private static function user_label(int $user_id): string
    {
        $u = get_userdata($user_id);
        return $u ? (string) $u->display_name : "ユーザー #{$user_id}";
    }

    /** @param array<int, array{id:int, type_name:string}> $types */
    private static function type_name(array $types, int $id): string
    {
        foreach ($types as $t) {
            if ($t['id'] === $id) {
                return $t['type_name'];
            }
        }
        return '';
    }

    private static function error_key(): string
    {
        return 'ims_ap_route_error_' . get_current_user_id();
    }

    private static function guard(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }
}
