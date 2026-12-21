<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 社員ごとの詳細（AdminListPage）からの書き込み：付与の取消と会社独自の追加付与（09 §5.5。Phase 5z-6）。
 *
 * ・追加付与：付与日・日数（0.5 刻み）・有効期限（空なら2年）・名目（必須）。種別 extra として保存する。
 * ・取消：理由（必須）。物理削除せず voided_at を入れる（取り消した付与は詳細・管理簿に取り消し線で残る）。
 * 権限：ims_manage_users。どちらも admin-post で受けて、詳細へ戻す。入力の誤りは5分だけ覚えておいて出す。
 */
final class AdminGrantActions
{
    private const CAP    = 'ims_manage_users';
    public const ADD     = 'ims_paid_leave_add_extra';
    public const VOID    = 'ims_paid_leave_void_grant';
    private const ERRORS = 'ims_paid_leave_grant_errors_';

    public static function init(): void
    {
        add_action('admin_post_' . self::ADD, [self::class, 'handle_add']);
        add_action('admin_post_' . self::VOID, [self::class, 'handle_void']);
    }

    public static function handle_add(): void
    {
        $uid = self::target_user();
        check_admin_referer(self::ADD . '_' . $uid);

        $input = [];
        foreach (['grant_date', 'granted_days', 'expires_on', 'note'] as $k) {
            $input[$k] = sanitize_text_field(wp_unslash((string) ($_POST[$k] ?? '')));
        }
        $checked = GrantEditRule::validate_extra($input, (string) PaidLeaveSettings::get()['start_date'], current_time('Y-m-d'));
        if ($checked['errors'] !== []) {
            self::back($uid, 'add_invalid', $checked['errors'], $input);
        }
        $id = GrantRepository::insert_extra($uid, $checked['values'], get_current_user_id(), current_time('mysql'));
        if ($id === false) {
            self::back($uid, 'add_invalid', ['保存できませんでした。時間をおいてもう一度お試しください。'], $input);
        }
        self::back($uid, 'added');
    }

    public static function handle_void(): void
    {
        $uid = self::target_user();
        $id  = isset($_POST['grant_id']) ? (int) $_POST['grant_id'] : 0;
        check_admin_referer(self::VOID . '_' . $id);

        $grant  = GrantRepository::find($id);
        if ($grant !== null && (int) $grant['user_id'] !== $uid) {
            $grant = null; // 別の社員の付与は扱わない
        }
        $reason = sanitize_text_field(wp_unslash((string) ($_POST['void_reason'] ?? '')));
        $errors = GrantEditRule::validate_void($grant, $reason);
        if ($errors !== []) {
            self::back($uid, 'void_invalid', $errors, ['grant_id' => (string) $id]);
        }
        if (!GrantRepository::void($id, $uid, get_current_user_id(), trim($reason), current_time('mysql'))) {
            self::back($uid, 'void_invalid', ['取り消せませんでした（ほかの人が先に取り消した可能性があります）。'], ['grant_id' => (string) $id]);
        }
        self::back($uid, 'voided');
    }

    // ── 詳細画面の部品（AdminListPage から呼ぶ） ─────────────────

    /** 結果のお知らせ。入力の誤りがあれば、送った値を返す（入れ直さなくて済むように）。 */
    public static function render_notice(): array
    {
        $notice = sanitize_key($_GET['pl_notice'] ?? '');
        $failed = [];
        if (in_array($notice, ['add_invalid', 'void_invalid'], true)) {
            $failed = get_transient(self::ERRORS . get_current_user_id());
            delete_transient(self::ERRORS . get_current_user_id());
            $failed = is_array($failed) ? $failed : [];
        }
        if ($notice === 'added') {
            echo '<div class="notice notice-success is-dismissible"><p>追加付与を入れました。</p></div>';
        } elseif ($notice === 'voided') {
            echo '<div class="notice notice-success is-dismissible"><p>付与を取り消しました。取り消した付与は、取り消し線を引いて残しています。</p></div>';
        } elseif ($failed !== []) {
            echo '<div class="notice notice-error"><p>' . esc_html($notice === 'add_invalid' ? '追加付与を入れていません。' : '取り消していません。') . '</p><ul>';
            foreach ((array) ($failed['errors'] ?? []) as $e) {
                echo '<li>' . esc_html((string) $e) . '</li>';
            }
            echo '</ul></div>';
        }
        return ['notice' => $notice, 'input' => (array) ($failed['input'] ?? [])];
    }

    /**
     * 付与の行の［取り消す］（理由を入れて送る）。
     *
     * @param array<string, mixed> $grant
     */
    public static function render_void_form(array $grant, bool $open = false): void
    {
        if (!empty($grant['voided_at'])) {
            return;
        }
        $id = (int) $grant['id'];
        ?>
        <details class="ims-pl-void"<?php echo $open ? ' open' : ''; ?>>
            <summary>取り消す</summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                  onsubmit="return confirm('この付与を取り消します。残日数から、この付与の分がなくなります。よろしいですか？');">
                <?php wp_nonce_field(self::VOID . '_' . $id); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::VOID); ?>">
                <input type="hidden" name="user_id" value="<?php echo (int) $grant['user_id']; ?>">
                <input type="hidden" name="grant_id" value="<?php echo $id; ?>">
                <label>理由 <input type="text" name="void_reason" maxlength="<?php echo GrantEditRule::MAX_TEXT; ?>" required placeholder="例：日数の入れ間違い"></label>
                <button type="submit" class="button button-small">取り消す</button>
            </form>
        </details>
        <?php
    }

    /**
     * 会社独自の追加付与のフォーム。
     *
     * @param array<string, string> $input 入力の誤りで戻ってきたときの値
     */
    public static function render_extra_form(int $uid, array $input, bool $open): void
    {
        $start = (string) PaidLeaveSettings::get()['start_date'];
        ?>
        <details class="ims-pl-extra"<?php echo $open ? ' open' : ''; ?>>
            <summary>会社独自の追加付与を入れる</summary>
            <?php if ($start === '') : ?>
                <p>先に「<a href="<?php echo esc_url(admin_url('admin.php?page=' . AdminSettingsPage::MENU_SLUG)); ?>">設定</a>」で管理を始めた日を入れてください。</p>
            <?php else : ?>
            <p class="description">法律で決まった付与のほかに、会社として特別に付与するときに使います（例：創立記念・永年勤続）。
                法律で決まった付与は、ここではなく「付与の確認」で入れます。追加付与があっても、年5日の取得義務の対象にはなりません。</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::ADD . '_' . $uid); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ADD); ?>">
                <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><label for="ims_pl_x_date">付与日</label></th>
                        <td><input type="date" id="ims_pl_x_date" name="grant_date" required min="<?php echo esc_attr($start); ?>" value="<?php echo esc_attr($input['grant_date'] ?? current_time('Y-m-d')); ?>"></td></tr>
                    <tr><th scope="row"><label for="ims_pl_x_days">日数</label></th>
                        <td><input type="number" id="ims_pl_x_days" name="granted_days" required min="0.5" max="<?php echo GrantEditRule::MAX_DAYS; ?>" step="0.5" class="small-text" value="<?php echo esc_attr($input['granted_days'] ?? ''); ?>"> 日
                            <p class="description">0.5 日（半日）刻みで入れます。</p></td></tr>
                    <tr><th scope="row"><label for="ims_pl_x_exp">有効期限</label></th>
                        <td><input type="date" id="ims_pl_x_exp" name="expires_on" value="<?php echo esc_attr($input['expires_on'] ?? ''); ?>">
                            <p class="description">空のままなら、付与日から2年（法律で決まった付与と同じ）。それより短くもできます。</p></td></tr>
                    <tr><th scope="row"><label for="ims_pl_x_note">名目</label></th>
                        <td><input type="text" id="ims_pl_x_note" name="note" required maxlength="<?php echo GrantEditRule::MAX_TEXT; ?>" class="regular-text" placeholder="例：創立記念の特別付与" value="<?php echo esc_attr($input['note'] ?? ''); ?>"></td></tr>
                </table>
                <p><button type="submit" class="button button-primary">追加付与を入れる</button></p>
            </form>
            <?php endif; ?>
        </details>
        <?php
    }

    // ── 部品 ───────────────────────────────────────────────

    private static function target_user(): int
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
        $uid = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
        if ($uid <= 0 || !get_userdata($uid)) {
            wp_die(esc_html__('社員が見つかりません。', 'ims-portal'), '', ['response' => 404]);
        }
        return $uid;
    }

    /**
     * @param array<int, string>    $errors
     * @param array<string, string> $input
     */
    private static function back(int $uid, string $notice, array $errors = [], array $input = []): never
    {
        if ($errors !== []) {
            set_transient(self::ERRORS . get_current_user_id(), ['errors' => $errors, 'input' => $input], 300);
        }
        wp_safe_redirect(add_query_arg(['page' => AdminListPage::MENU_SLUG, 'user_id' => $uid, 'pl_notice' => $notice], admin_url('admin.php')));
        exit;
    }
}
