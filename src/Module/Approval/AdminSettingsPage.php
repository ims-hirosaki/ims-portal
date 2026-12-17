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
 * 5e で「申請の種類」ブロック、5i で「通知の設定」ブロック、5m-1 で「領収書ファイルの保存」ブロックを置いた。
 * カレンダーと、領収書の Google ドライブへの保存は 06 で同じ画面に足す。
 *
 * 申請の種類：一覧（ドラッグで並べ替え・名前の変更・使う/使わない）と「＋ 種類を追加」（§2.1）。
 * 種別は削除しない（過去の申請が参照するため）。
 * 権限：ims_manage_masters（hr_admin・administrator。§2.1「hr_admin / administrator が追加・無効化できる」）。
 *
 * 通知の設定（§2.3）：共通の通知先と種類ごとの通知先（Google Chat のチャットルーム URL）。テスト送信ができる。
 * URL は認証情報なので、変えられるのはシステム管理者（ims_manage_system）だけ（打刻の通知先と同じ）。
 * 人事管理担当者には「設定済み／未設定」だけを見せる。Gmail での代わりの送信（Tier 2）は 06 で足す。
 */
final class AdminSettingsPage
{
    public const MENU_SLUG    = 'ims-approval-settings';
    private const CAP         = 'ims_manage_masters';
    private const NONCE_LIST  = 'ims_save_approval_types';
    private const NONCE_ADD   = 'ims_add_approval_type';
    private const NONCE_NOTIFY = 'ims_save_approval_notify';
    private const NONCE_TEST   = 'ims_test_approval_notify';
    private const NOTIFY_CAP   = 'ims_manage_system';
    private const NONCE_FILES  = 'ims_save_approval_files';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 13);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_' . self::NONCE_LIST, [self::class, 'handle_save_list']);
        add_action('admin_post_' . self::NONCE_ADD, [self::class, 'handle_add']);
        add_action('admin_post_' . self::NONCE_NOTIFY, [self::class, 'handle_save_notify']);
        add_action('admin_post_' . self::NONCE_TEST, [self::class, 'handle_test_notify']);
        add_action('admin_post_' . self::NONCE_FILES, [self::class, 'handle_save_files']);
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

    /** 通知先の保存（システム管理者だけ）。 */
    public static function handle_save_notify(): void
    {
        self::guard_notify();
        check_admin_referer(self::NONCE_NOTIFY);

        $result = ApprovalNotifySettings::normalize(
            ApprovalNotifySettings::raw(),
            [
                'global'       => (string) wp_unslash($_POST['notify_global'] ?? ''),
                'global_clear' => !empty($_POST['notify_global_clear']),
                'types'        => isset($_POST['notify_type']) && is_array($_POST['notify_type']) ? wp_unslash($_POST['notify_type']) : [],
                'types_clear'  => isset($_POST['notify_type_clear']) && is_array($_POST['notify_type_clear']) ? wp_unslash($_POST['notify_type_clear']) : [],
            ],
            array_column(RouteRepository::types(), 'id'),
            [\IMS\Support\Crypto::class, 'encrypt']
        );
        if (!$result['ok']) {
            self::back('error', $result['message'], 'notify');
        }
        ApprovalNotifySettings::save($result['raw']);
        self::back('notify_saved', null, 'notify');
    }

    /** テスト送信。入力中の URL があればそれを、無ければ保存済みの通知先（種類ごと→共通）に送る。 */
    public static function handle_test_notify(): void
    {
        self::guard_notify();
        check_admin_referer(self::NONCE_TEST);

        $typed   = trim((string) wp_unslash($_POST['test_url'] ?? ''));
        $type_id = (int) ($_POST['test_type'] ?? 0);
        $url     = $typed !== '' ? $typed : ($type_id > 0 ? ApprovalNotifySettings::webhook_for($type_id) : self::saved_global());
        if ($url === '') {
            self::back('test_no_url', null, 'notify');
        }
        if (!ApprovalNotifySettings::is_valid_url($url)) {
            self::back('error', 'URL の形が正しくありません。https://chat.googleapis.com/ で始まる URL を貼り付けてください。', 'notify');
        }
        $user   = wp_get_current_user();
        $result = \IMS\Support\Google\ChatNotifier::send_now($url, "【稟議】通知のテスト送信です。\nこの通知が見えていれば、稟議の通知先の設定は正しく動いています。\n送信者：{$user->display_name} / 送信日時：" . current_time('Y年n月j日 H:i'));
        if ($result === true) {
            self::back('test_ok', null, 'notify');
        }
        self::back('test_ng', $result->get_error_message(), 'notify');
    }

    /** 領収書ファイルの上限の保存（5m-1）。 */
    public static function handle_save_files(): void
    {
        self::guard();
        check_admin_referer(self::NONCE_FILES);
        $mb = ReceiptRules::normalize_max_mb(wp_unslash($_POST['max_mb'] ?? ''));
        if ($mb === null) {
            self::back('error', '1ファイルの上限は 1〜' . ReceiptRules::MAX_MB_LIMIT . ' の数字（MB）で入力してください。', 'files');
        }
        ReceiptStore::save_max_mb($mb);
        self::back('files_saved', null, 'files');
    }

    private static function saved_global(): string
    {
        $enc = ApprovalNotifySettings::raw()['global'];
        return $enc === '' ? '' : \IMS\Support\Crypto::decrypt($enc);
    }

    public static function render($unused = ''): void
    {
        self::guard();

        $types  = RouteRepository::types();
        $routes = RouteRepository::all_routes();
        $notice = sanitize_key($_GET['ims_notice'] ?? '');
        $error  = in_array($notice, ['error', 'test_ng'], true) ? get_transient(self::error_key()) : false;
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
            <?php elseif ($notice === 'files_saved') : ?>
                <div class="notice notice-success is-dismissible"><p>領収書ファイルの設定を保存しました。</p></div>
            <?php elseif ($notice === 'notify_saved') : ?>
                <div class="notice notice-success is-dismissible"><p>通知の設定を保存しました。</p></div>
            <?php elseif ($notice === 'test_ok') : ?>
                <div class="notice notice-success is-dismissible"><p>テストの通知を送りました。Google Chat のルームを確認してください。</p></div>
            <?php elseif ($notice === 'test_no_url') : ?>
                <div class="notice notice-warning is-dismissible"><p>通知先のチャットルーム URL を入力するか保存してから、テスト送信してください。</p></div>
            <?php elseif ($notice === 'db_error') : ?>
                <div class="notice notice-error is-dismissible"><p>保存に失敗しました。もう一度お試しください。</p></div>
            <?php elseif ($notice === 'test_ng') : ?>
                <div class="notice notice-error is-dismissible"><p>テスト送信に失敗しました。<?php echo is_string($error) ? esc_html($error) : ''; ?></p></div>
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

            <?php self::render_notify_block($types); ?>
            <?php self::render_files_block(); ?>
        </div>
        <?php
    }

    /** @param array<int, array{id:int, type_name:string, is_active:bool}> $types */
    private static function render_notify_block(array $types): void
    {
        $raw      = ApprovalNotifySettings::raw();
        $can_edit = current_user_can(self::NOTIFY_CAP);
        ?>
        <section class="ims-ap-block ims-ap-notify" id="notify">
            <h2>通知の設定（Google Chat）</h2>
            <p class="ims-note">
                申請が出されたとき・承認されたとき・決裁完了／差し戻し／却下になったときに、Google Chat のチャットルームへお知らせを送ります。<br>
                お知らせは「○○ さんへ」と宛先を書いてルームに投稿します（個人あてには送れません）。申請の理由などの文章は載せません。<br>
                種類ごとの通知先を入れると、その種類だけ別のルームに送ります。空欄の種類は共通の通知先に送ります。どちらも無ければ送りません。
            </p>
            <?php if (!$can_edit) : ?>
                <p class="ims-ap-warn">通知先の URL は、システム管理者だけが変更できます。</p>
                <table class="widefat ims-ap-notify-table">
                    <tbody>
                        <tr><th>共通の通知先</th><td><?php echo $raw['global'] !== '' ? '設定済み' : '未設定'; ?></td></tr>
                        <?php foreach ($types as $t) : ?>
                            <tr><th><?php echo esc_html($t['type_name']); ?></th><td><?php echo isset($raw['types'][$t['id']]) ? '個別に設定済み' : '共通の通知先に送る'; ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php return; ?>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::NONCE_NOTIFY); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::NONCE_NOTIFY); ?>">
                <table class="widefat ims-ap-notify-table">
                    <tbody>
                        <tr class="is-global">
                            <th><label for="ims-notify-global">共通の通知先</label></th>
                            <td>
                                <div class="ims-ap-url-row">
                                    <input type="url" id="ims-notify-global" name="notify_global" class="large-text" autocomplete="off"
                                           placeholder="<?php echo $raw['global'] !== '' ? '設定済み（変えるときだけ入力）' : 'https://chat.googleapis.com/v1/spaces/...'; ?>">
                                    <button type="button" class="button ims-ap-test" data-input="ims-notify-global" data-type="0">テスト送信</button>
                                </div>
                                <?php if ($raw['global'] !== '') : ?>
                                    <label class="ims-sub"><input type="checkbox" name="notify_global_clear" value="1"> 設定済みの URL を削除する</label>
                                <?php else : ?>
                                    <span class="ims-sub">未設定（種類ごとの通知先が無い申請は、お知らせを送りません）</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php foreach ($types as $t) : ?>
                            <?php $set = isset($raw['types'][$t['id']]); $field = 'ims-notify-type-' . $t['id']; ?>
                            <tr>
                                <th><label for="<?php echo esc_attr($field); ?>"><?php echo esc_html($t['type_name']); ?></label></th>
                                <td>
                                    <div class="ims-ap-url-row">
                                        <input type="url" id="<?php echo esc_attr($field); ?>" name="notify_type[<?php echo esc_attr((string) $t['id']); ?>]" class="large-text" autocomplete="off"
                                               placeholder="<?php echo $set ? '個別に設定済み（変えるときだけ入力）' : '空欄なら共通の通知先に送ります'; ?>">
                                        <button type="button" class="button ims-ap-test" data-input="<?php echo esc_attr($field); ?>" data-type="<?php echo esc_attr((string) $t['id']); ?>">テスト送信</button>
                                    </div>
                                    <?php if ($set) : ?>
                                        <label class="ims-sub"><input type="checkbox" name="notify_type_clear[<?php echo esc_attr((string) $t['id']); ?>]" value="1"> 個別の URL を削除する（共通の通知先に送るようにする）</label>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="ims-sub">Google Chat のルームを開き、「アプリと統合」→「Webhook を管理」で作った URL を貼り付けてください。保存するときに暗号化されます。空欄のまま保存すると、今の設定を変えません。</p>
                <?php submit_button('通知の設定を保存'); ?>
            </form>

            <?php /* テスト送信用の別フォーム（フォームの入れ子はできないため外に置き、JS が入力中の URL を写して送る） */ ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="ims-ap-test-form" hidden>
                <?php wp_nonce_field(self::NONCE_TEST); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::NONCE_TEST); ?>">
                <input type="hidden" name="test_url" value="">
                <input type="hidden" name="test_type" value="0">
            </form>
        </section>
        <?php
    }

    /** 領収書ファイルの保存（§2.4。5m-1：サーバー内に保存。Google ドライブは 06 で足す）。 */
    private static function render_files_block(): void
    {
        $server = (int) wp_max_upload_size();
        ?>
        <section class="ims-ap-block" id="files">
            <h2>領収書ファイルの保存</h2>
            <p class="ims-note">
                経費精算の申請で添付する領収書の設定です。添付できるのは JPEG・PNG・PDF のファイル1つです。<br>
                領収書はこのサイトのサーバーの中に保存し、申請した本人・承認する人・人事管理担当者だけが開けます。<br>
                Google ドライブへの保存は、Google との連携を設定したあとに選べるようになります。
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::NONCE_FILES); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::NONCE_FILES); ?>">
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">保存先</th>
                        <td>このサイトのサーバー</td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ims-ap-max-mb">1ファイルの上限</label></th>
                        <td>
                            <input type="number" id="ims-ap-max-mb" name="max_mb" min="1" max="<?php echo esc_attr((string) ReceiptRules::MAX_MB_LIMIT); ?>" step="1" class="small-text" value="<?php echo esc_attr((string) ReceiptStore::max_mb()); ?>"> MB
                            <?php if ($server > 0 && $server < ReceiptStore::max_mb() * 1048576) : ?>
                                <p class="ims-ap-warn">このサーバーが受け取れるのは <?php echo esc_html(ReceiptRules::size_label($server)); ?> までのため、実際の上限は <?php echo esc_html(ReceiptRules::size_label($server)); ?> になります。広げるにはサーバーの設定の変更が必要です。</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
                <?php submit_button('領収書ファイルの設定を保存'); ?>
            </form>
        </section>
        <?php
    }

    private static function guard_notify(): void
    {
        if (!current_user_can(self::NOTIFY_CAP)) {
            wp_die(esc_html__('この操作を行う権限がありません。', 'ims-portal'), '', ['response' => 403]);
        }
    }

    /** 処理のあと画面へ戻る（エラーの文面は一時保存して次の表示で出す）。 */
    private static function back(string $notice, ?string $message = null, string $anchor = ''): void
    {
        if ($message !== null) {
            set_transient(self::error_key(), $message, 60);
        }
        wp_safe_redirect(add_query_arg(['ims_notice' => $notice], admin_url('admin.php?page=' . self::MENU_SLUG)) . ($anchor !== '' ? '#' . $anchor : ''));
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
