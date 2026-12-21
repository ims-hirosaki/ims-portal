<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Core\Layout;
use IMS\Module\Attendance\BusinessRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * スタッフ向け「申請・承認」画面 `/portal/approval/`（05 §5.1。①画面）。
 *
 * 上部を「新規申請」「申請履歴」の2タブにする（?tab=history で履歴）。
 *
 * 5f-1：新規申請タブ。
 * ・下書きがあれば上部にお知らせを出し、開く・削除ができる（§5.1.1「下書き通知バナー」）。
 * ・「申請の種類」を選ぶと、その種類のフォームにページの再読み込みなしで切り替わる（§3.1。全種類のフォームを
 *   描いておき JS で出し分ける）。入力があれば確認してから切り替え、入力は消す。
 * ・フォームの末尾に「承認されると何が起きるか」の説明と、承認ルートのプレビュー（§5.1.1）を出す。
 * ・ボタンは「提出する」（5f-2）と「下書き保存」。
 *
 * 5g：申請履歴タブ（§5.1.2）。
 * ・提出した申請を新しい順に並べ、左端にステータス色の帯とバッジを付ける。行を開くと入力内容・差し戻し／却下の
 *   コメント・承認ルートの進み具合・承認ログを見られる。
 * ・審査中・差し戻しは「取り下げる」、差し戻しは「修正して再提出」（新規申請タブに ?resubmit=ID で読み込む。種類は変えられない）。
 * ・タブには審査中と差し戻しの合計件数を出す（§5.1）。
 *
 * 5h：「承認待ち」タブ（?tab=review。§5.2 の②③画面。中身は ApprovalReviewView）。承認者のロールを持つ人と、
 *     いま自分の承認待ちがある人にだけ出す。タブには自分の承認待ちの件数を出す。
 *
 * 5m-1：経費精算の領収書。フォームでファイルを選ぶ（ドラッグ＆ドロップも可）とすぐアップロードする（REST approval/receipts）。
 *       ファイルは `?receipt=<申請ID>` を通してだけ渡す（ReceiptStore::serve。画面の描画より先に処理する）。
 */
final class ApprovalPage
{
    public const SLUG = 'approval';


    public static function init(): void
    {
        add_action('ims_portal_register_page', static function (string $router_class): void {
            $router_class::register(self::SLUG, self::class);
        });
        add_action('wp_enqueue_scripts', [self::class, 'enqueue'], 20);
        // ログインの確認（AuthGuard・優先度5）のあと、画面を描く（Router・優先度10）より前
        add_action('template_redirect', [self::class, 'maybe_serve_receipt'], 8);
    }

    /** 領収書を開くリンク（5m-1）。 */
    public static function receipt_url(int $approval_id): string
    {
        return self::url(['receipt' => $approval_id]);
    }

    public static function maybe_serve_receipt(): void
    {
        if (get_query_var('ims_portal_page') !== self::SLUG || !isset($_GET['receipt'])) {
            return;
        }
        ReceiptStore::serve((int) $_GET['receipt'], get_current_user_id());
    }

    public static function url(array $args = []): string
    {
        return add_query_arg($args, home_url('/portal/' . self::SLUG . '/'));
    }

    public static function enqueue(): void
    {
        if (get_query_var('ims_portal_page') !== self::SLUG) {
            return;
        }
        wp_enqueue_style('ims-approval', IMS_PORTAL_URL . 'assets/css/approval.css', ['ims-portal-layout'], IMS_PORTAL_VERSION);
        wp_enqueue_script('ims-approval', IMS_PORTAL_URL . 'assets/js/approval.js', ['ims-portal-js'], IMS_PORTAL_VERSION, true);
        wp_localize_script('ims-approval', 'imsApproval', [
            'pageUrl'         => self::url(),
            'receiptMaxBytes' => ReceiptStore::max_bytes(),
            'receiptMaxLabel' => ReceiptRules::size_label(ReceiptStore::max_bytes()),
        ]);
    }

    public static function render(): void
    {
        $user_id = get_current_user_id();
        $history  = ApprovalRepository::history_for_user($user_id);
        $badge    = ApprovalHistoryPresenter::badge_count($history);
        $assigned = ApprovalReviewCalculator::assigned_to(ApprovalRepository::pending_with_steps(), $user_id);
        $reviewer = ApprovalReviewView::is_visible($assigned);

        $tabs = ['new', 'history'];
        if ($reviewer) {
            $tabs[] = 'review';
        }
        $requested = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : 'new';
        $tab = in_array($requested, $tabs, true) ? $requested : 'new';

        Layout::render_header('申請・承認');
        ?>
        <div class="ap-wrap">
            <h1 class="ap-title">申請・承認</h1>
            <nav class="ap-tabs" aria-label="表示の切り替え">
                <a class="ap-tab<?php echo $tab === 'new' ? ' is-current' : ''; ?>" href="<?php echo esc_url(self::url()); ?>"<?php echo $tab === 'new' ? ' aria-current="page"' : ''; ?>>新規申請</a>
                <a class="ap-tab<?php echo $tab === 'history' ? ' is-current' : ''; ?>" href="<?php echo esc_url(self::url(['tab' => 'history'])); ?>"<?php echo $tab === 'history' ? ' aria-current="page"' : ''; ?>>申請履歴<?php if ($badge > 0) : ?><span class="ap-tab-badge" aria-label="審査中・差し戻し <?php echo esc_attr((string) $badge); ?> 件"><?php echo esc_html((string) $badge); ?></span><?php endif; ?></a>
                <?php if ($reviewer) : ?>
                    <a class="ap-tab<?php echo $tab === 'review' ? ' is-current' : ''; ?>" href="<?php echo esc_url(self::url(['tab' => 'review'])); ?>"<?php echo $tab === 'review' ? ' aria-current="page"' : ''; ?>>承認待ち<?php if ($assigned !== []) : ?><span class="ap-tab-badge" aria-label="あなたへの承認待ち <?php echo esc_attr((string) count($assigned)); ?> 件"><?php echo esc_html((string) count($assigned)); ?></span><?php endif; ?></a>
                <?php endif; ?>
            </nav>
            <?php
            if ($tab === 'history') {
                self::render_history_tab($user_id, $history);
            } elseif ($tab === 'review') {
                ApprovalReviewView::render($user_id, $assigned);
            } else {
                self::render_new_tab($user_id);
            }
            ?>
        </div>
        <?php
        Layout::render_footer();
    }

    private static function render_new_tab(int $user_id): void
    {
        $types   = ApprovalService::selectable_types();
        $drafts  = ApprovalRepository::drafts_for_user($user_id);
        $draft   = null;
        $values  = [];
        $draft_id = isset($_GET['draft']) ? (int) $_GET['draft'] : 0;
        if ($draft_id > 0) {
            $row = ApprovalRepository::find_owned($draft_id, $user_id);
            if ($row !== null && (string) $row['status'] === ApprovalStateMachine::DRAFT) {
                $draft  = $row;
                $values = ApprovalRepository::input_meta($draft_id);
            }
        }
        // 差し戻しの再提出（5g）
        $resubmit = null;
        $resubmit_id = isset($_GET['resubmit']) ? (int) $_GET['resubmit'] : 0;
        if ($resubmit_id > 0 && $draft === null) {
            $row = ApprovalRepository::find_owned($resubmit_id, $user_id);
            if ($row !== null && (string) $row['status'] === ApprovalStateMachine::REJECTED) {
                $resubmit = $row;
                $values   = ApprovalRepository::input_meta($resubmit_id);
            }
        }
        $current_type = $draft !== null ? (int) $draft['approval_type_id'] : ($resubmit !== null ? (int) $resubmit['approval_type_id'] : 0);
        // 月次勤務表の「申請画面を開く」から来たとき（5w）：有給休暇申請を選んで日付・区分を入れておく
        if ($draft === null && $resubmit === null && isset($_GET['apply']) && $_GET['apply'] === 'paid_leave') {
            $prefill = PaidLeaveCheck::prefill_values(
                sanitize_key((string) ($_GET['leave_type'] ?? '')),
                sanitize_text_field((string) wp_unslash($_GET['date'] ?? ''))
            );
            foreach ($types as $t) {
                if ($t['type_code'] === 'paid_leave') {
                    $current_type = (int) $t['id'];
                    $values       = $prefill;
                    break;
                }
            }
        }
        $saved = isset($_GET['saved']);
        $submitted = isset($_GET['submitted']) ? ApprovalRepository::find_owned((int) $_GET['submitted'], $user_id) : null;
        ?>
        <?php if ($submitted !== null && (string) $submitted['status'] === ApprovalStateMachine::PENDING) : ?>
            <?php $first = ApprovalRouteResolver::approver_at(ApprovalRepository::route_snapshot((int) $submitted['id']) ?? [], 1); ?>
            <?php $first_user = $first !== null ? get_userdata($first) : false; ?>
            <div class="ap-notice is-success" role="status">
                提出しました。<?php echo $first_user ? esc_html((string) $first_user->display_name) . ' さんの確認を待っています。' : ''; ?>
            </div>
            <?php // 有給の残日数が足りない申請は止めずに、注意だけ出す（09 §6・5z-9） ?>
            <?php $balance = PaidLeaveGuard::balance_warning($user_id, ApprovalRepository::input_meta((int) $submitted['id']), (int) $submitted['id'], false); ?>
            <?php if ($balance !== null) : ?>
                <div class="ap-notice is-warning" role="status">
                    <p class="ap-notice-title">有給の残日数が足りません</p>
                    <p><?php echo esc_html($balance); ?></p>
                    <p>取り下げるときは、上の「申請履歴」タブから取り下げてください。</p>
                </div>
            <?php endif; ?>
        <?php elseif ($saved && $draft !== null) : ?>
            <div class="ap-notice is-success" role="status">下書きを保存しました。</div>
        <?php elseif ($resubmit_id > 0 && $resubmit === null) : ?>
            <div class="ap-notice is-error" role="alert">その申請は再提出できません（差し戻し中ではありません）。</div>
        <?php elseif ($resubmit !== null) : ?>
            <?php $decision = ApprovalHistoryPresenter::last_decision(ApprovalRepository::logs_for([$resubmit_id])[$resubmit_id] ?? [], ApprovalStateMachine::REJECTED); ?>
            <div class="ap-notice is-warning" role="status">
                <p class="ap-notice-title">差し戻された申請を修正しています</p>
                <?php if ($decision !== null) : ?>
                    <p><?php echo esc_html(ApprovalViewParts::user_name($decision['approver_id'])); ?> さんのコメント：<?php echo nl2br(esc_html((string) $decision['comment'])); ?></p>
                <?php endif; ?>
                <p>直したら「再提出する」を押してください。承認は最初のステップからやり直しになります。<a href="<?php echo esc_url(self::url()); ?>">やめる</a></p>
            </div>
        <?php elseif ($draft_id > 0 && $draft === null) : ?>
            <div class="ap-notice is-error" role="alert">その下書きは開けません（提出済みか、削除されています）。</div>
        <?php endif; ?>

        <?php if ($drafts !== [] && $resubmit === null) : ?>
            <section class="ap-drafts" aria-label="保存中の下書き">
                <p class="ap-drafts-head">保存中の下書きが <strong><?php echo esc_html((string) count($drafts)); ?></strong> 件あります。</p>
                <ul>
                    <?php foreach ($drafts as $d) : ?>
                        <li<?php echo $draft !== null && (int) $draft['id'] === $d['id'] ? ' class="is-open"' : ''; ?>>
                            <span class="ap-drafts-name"><?php echo esc_html($d['type_name']); ?></span>
                            <span class="ap-drafts-date"><?php echo esc_html(mysql2date('n月j日 H:i', $d['updated_at'])); ?> 保存</span>
                            <?php if ($draft !== null && (int) $draft['id'] === $d['id']) : ?>
                                <span class="ap-drafts-current">編集中</span>
                            <?php else : ?>
                                <a class="ap-btn ap-btn-small" href="<?php echo esc_url(self::url(['draft' => $d['id']])); ?>">下書きを開く</a>
                            <?php endif; ?>
                            <button type="button" class="ap-btn ap-btn-small ap-btn-danger ap-draft-delete" data-id="<?php echo esc_attr((string) $d['id']); ?>">削除</button>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($resubmit !== null && self::form_of($types, $current_type) === null) : ?>
            <p class="ap-empty">この申請の種類は現在申請できないため、再提出できません。申請履歴から取り下げてください。</p>
            <?php return; ?>
        <?php endif; ?>

        <?php if ($types === []) : ?>
            <p class="ap-empty">いま申請できる種類がありません。人事に問い合わせてください。</p>
            <?php return; ?>
        <?php endif; ?>

        <?php
        $trips      = ApprovalRepository::linkable_trips($user_id);
        $businesses = BusinessRepository::all(false);
        ?>
        <form class="ap-form" id="ap-form" novalidate data-draft-id="<?php echo esc_attr($draft !== null ? (string) $draft['id'] : ''); ?>" data-resubmit-id="<?php echo esc_attr($resubmit !== null ? (string) $resubmit['id'] : ''); ?>">
            <div class="ap-type-row">
                <label for="ap-type" class="ap-type-label">申請の種類</label>
                <select id="ap-type" class="ap-type-select" name="approval_type_id"<?php echo $resubmit !== null ? ' disabled' : ''; ?>>
                    <option value="">選んでください</option>
                    <?php foreach ($types as $t) : ?>
                        <option value="<?php echo esc_attr((string) $t['id']); ?>" data-form="<?php echo esc_attr($t['form_key']); ?>" <?php selected($current_type, $t['id']); ?>><?php echo esc_html($t['type_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <p class="ap-error ap-error-form" data-error-for="_form" hidden></p>

            <?php foreach (ApprovalFormDefinition::definitions() as $form_key => $fields) : ?>
                <fieldset class="ap-fields" data-form="<?php echo esc_attr($form_key); ?>" hidden>
                    <legend class="screen-reader-text">入力項目</legend>
                    <?php foreach ($fields as $name => $def) : ?>
                        <?php $mine = $current_type > 0 && self::form_of($types, $current_type) === $form_key; ?>
                        <?php if ($def['type'] === 'receipt') : ?>
                            <?php self::render_receipt_field($form_key, $name, $def, $mine ? $values : [], $mine ? (int) ($draft['id'] ?? $resubmit['id'] ?? 0) : 0); ?>
                        <?php else : ?>
                            <?php self::render_field($form_key, $name, $def, $mine ? ($values[$name] ?? '') : '', $trips, $businesses); ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($form_key === ApprovalTypeCatalog::PAID_LEAVE) { self::render_leave_balance($user_id, $resubmit !== null ? $resubmit_id : (int) ($draft['id'] ?? 0)); } ?>
                    <?php self::render_effects($form_key); ?>
                </fieldset>
            <?php endforeach; ?>

            <?php foreach ($types as $t) : ?>
                <?php $route = ApprovalService::resolve_route($user_id, $t['id']); ?>
                <section class="ap-route" data-type="<?php echo esc_attr((string) $t['id']); ?>" data-route-ok="<?php echo $route['ok'] ? '1' : '0'; ?>" hidden>
                    <h2 class="ap-route-title">承認ルート</h2>
                    <?php self::render_route_preview($route); ?>
                </section>
            <?php endforeach; ?>

            <div class="ap-actions" hidden>
                <button type="submit" class="ap-btn ap-btn-primary" id="ap-submit" data-action="submit"><?php echo $resubmit !== null ? '再提出する' : '提出する'; ?></button>
                <?php if ($resubmit === null) : ?>
                    <button type="submit" class="ap-btn" id="ap-save-draft" data-action="draft">下書き保存</button>
                <?php endif; ?>
                <span class="ap-actions-note" id="ap-submit-blocked" hidden><?php echo $resubmit !== null ? '承認ルートが決まらないため再提出できません。人事に連絡してください。' : '承認ルートが決まらないため提出できません。下書きとして保存はできます。'; ?></span>
            </div>
        </form>
        <?php
    }

    /** @param array<int, array{id:int, form_key:string}> $types */
    private static function form_of(array $types, int $type_id): ?string
    {
        foreach ($types as $t) {
            if ($t['id'] === $type_id) {
                return $t['form_key'];
            }
        }
        return null;
    }

    /**
     * @param array{label:string, type:string, required:bool, choices?:array<string,string>} $def
     * @param array<int, array{id:int, status:string, trip_start_date:string, trip_end_date:string, destination:string}> $trips
     * @param array<int, array<string, mixed>> $businesses
     */
    private static function render_field(string $form_key, string $name, array $def, string $value, array $trips, array $businesses): void
    {
        $id = "ap-{$form_key}-{$name}";
        $req = $def['required'] ? ' <span class="ap-req">必須</span>' : '';
        $type = $def['type'];
        $extra = '';
        if ($form_key === ApprovalTypeCatalog::PAID_LEAVE && in_array($name, ['leave_time_start', 'leave_time_end'], true)) {
            $extra = ' data-show-when="hourly"';
        }
        if ($form_key === ApprovalTypeCatalog::PAID_LEAVE && $name === 'leave_end_date') {
            $extra = ' data-show-when="full"';
        }
        ?>
        <div class="ap-field ap-field-<?php echo esc_attr($type); ?>"<?php echo $extra; ?>>
            <?php if ($type === 'choice') : ?>
                <span class="ap-label" id="<?php echo esc_attr($id); ?>-label"><?php echo esc_html($def['label']); ?><?php echo $req; ?></span>
                <div class="ap-pills" role="radiogroup" aria-labelledby="<?php echo esc_attr($id); ?>-label">
                    <?php foreach ($def['choices'] as $cv => $cl) : ?>
                        <label class="ap-pill"><input type="radio" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($cv); ?>" <?php checked($value, $cv); ?>><span><?php echo esc_html($cl); ?></span></label>
                    <?php endforeach; ?>
                </div>
            <?php else : ?>
                <label class="ap-label" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($def['label']); ?><?php echo $req; ?></label>
                <?php if ($type === 'textarea') : ?>
                    <textarea id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" rows="3" maxlength="2000"><?php echo esc_textarea($value); ?></textarea>
                <?php elseif ($type === 'business') : ?>
                    <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>">
                        <option value="">選んでください</option>
                        <?php foreach ($businesses as $b) : ?>
                            <option value="<?php echo esc_attr((string) $b['business_id']); ?>" <?php selected($value, (string) $b['business_id']); ?>><?php echo esc_html((string) $b['business_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php elseif ($type === 'trip') : ?>
                    <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>">
                        <option value="">紐付けない</option>
                        <?php foreach ($trips as $tr) : ?>
                            <option value="<?php echo esc_attr((string) $tr['id']); ?>" <?php selected($value, (string) $tr['id']); ?>><?php echo esc_html(self::trip_label($tr)); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else : ?>
                    <input id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>"
                        type="<?php echo esc_attr(['date' => 'date', 'time' => 'time', 'amount' => 'text', 'text' => 'text'][$type] ?? 'text'); ?>"
                        value="<?php echo esc_attr($value); ?>"
                        <?php echo $type === 'amount' ? 'inputmode="numeric" placeholder="例：3000"' : ''; ?>
                        <?php echo $type === 'text' ? 'maxlength="200"' : ''; ?>>
                    <?php if ($form_key === ApprovalTypeCatalog::OVERTIME && $name === 'overtime_end_time') : ?>
                        <span class="ap-hint" data-overnight hidden>翌日の時刻として扱います（日をまたぐ残業）。</span>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
            <p class="ap-error" data-error-for="<?php echo esc_attr($name); ?>" hidden></p>
        </div>
        <?php
    }

    /**
     * 領収書の欄（5m-1。§5.1.1「ドラッグ&ドロップ対応のアップロードゾーン」）。選んだらすぐアップロードし、
     * 返ってきた token を隠し項目に入れる（下書き保存・提出のときに一緒に送る）。
     *
     * @param array{label:string, required:bool} $def
     * @param array<string, string> $values 開いている下書き・再提出の申請の入力（無ければ空）
     */
    private static function render_receipt_field(string $form_key, string $name, array $def, array $values, int $approval_id): void
    {
        $id      = "ap-{$form_key}-{$name}";
        $token   = (string) ($values[$name] ?? '');
        $current = $token !== '' ? (string) ($values['receipt_name'] ?? '領収書') : '';
        $limit   = ReceiptRules::size_label(ReceiptStore::max_bytes());
        ?>
        <div class="ap-field ap-field-receipt" data-receipt>
            <span class="ap-label" id="<?php echo esc_attr($id); ?>-label"><?php echo esc_html($def['label']); ?><?php echo $def['required'] ? ' <span class="ap-req">必須</span>' : ''; ?></span>
            <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($token); ?>">
            <div class="ap-receipt-drop" data-receipt-drop>
                <p class="ap-receipt-current" data-receipt-current<?php echo $current === '' ? ' hidden' : ''; ?>>
                    <span class="ap-receipt-icon" aria-hidden="true">📎</span>
                    <span data-receipt-name><?php echo esc_html($current); ?></span>
                    <?php if ($current !== '' && $approval_id > 0) : ?>
                        <a href="<?php echo esc_url(self::receipt_url($approval_id)); ?>" target="_blank" rel="noopener" data-receipt-saved-link>開く</a>
                    <?php endif; ?>
                </p>
                <p class="ap-receipt-status" data-receipt-status aria-live="polite" hidden></p>
                <p class="ap-receipt-prompt">
                    ここにファイルをドラッグするか、
                    <label class="ap-btn ap-btn-small ap-receipt-pick">
                        <span data-receipt-pick-label><?php echo $current === '' ? 'ファイルを選ぶ' : '別のファイルに差し替える'; ?></span>
                        <input type="file" id="<?php echo esc_attr($id); ?>" class="ap-receipt-input" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" aria-labelledby="<?php echo esc_attr($id); ?>-label">
                    </label>
                </p>
            </div>
            <span class="ap-hint">JPEG・PNG・PDF のファイルを1つ（<?php echo esc_html($limit); ?>まで）。領収書が何枚もあるときは、1つの PDF にまとめてください。</span>
            <p class="ap-error" data-error-for="<?php echo esc_attr($name); ?>" hidden></p>
        </div>
        <?php
    }

    /** @param array{id:int, status:string, trip_start_date:string, trip_end_date:string, destination:string} $tr */
    private static function trip_label(array $tr): string
    {
        $period = $tr['trip_start_date'] !== '' ? mysql2date('n/j', $tr['trip_start_date']) . '〜' . mysql2date('n/j', $tr['trip_end_date'] ?: $tr['trip_start_date']) : '';
        return trim("{$period} {$tr['destination']}") . '（' . ApprovalStateMachine::label($tr['status']) . '）';
    }

    /**
     * 有給休暇の申請画面に出す、いま申請できる残り（09 §6・5z-9）。有給をポータルで管理していない人には出さない。
     * 残日数 − 決裁済みでこれから取る予定 − 審査中・差し戻しの申請（いま直している申請は除く）。
     */
    private static function render_leave_balance(int $user_id, int $exclude_id): void
    {
        $o = PaidLeaveGuard::balance_overview($user_id, $exclude_id);
        if ($o === null) {
            return;
        }
        ?>
        <aside class="ap-leave-balance">
            <p class="ap-leave-balance-title">いま申請できる有給の残り：<strong class="<?php echo $o['available_negative'] ? 'is-negative' : ''; ?>"><?php echo esc_html((string) $o['available']); ?></strong></p>
            <p class="ap-leave-balance-detail">
                残日数 <?php echo esc_html((string) $o['remaining']); ?>
                <?php if ($o['scheduled'] !== null) : ?>・決裁済みでこれから取る予定 <?php echo esc_html((string) $o['scheduled']); ?><?php endif; ?>
                <?php if ($o['pending'] !== null) : ?>・審査中や差し戻しの申請 <?php echo esc_html((string) $o['pending']); ?><?php endif; ?>
                ／ 時間休はあと <?php echo (int) $o['hourly_remaining']; ?>時間（1年で <?php echo (int) $o['hourly_limit']; ?>時間まで）
            </p>
            <p class="ap-leave-balance-detail">残りより多く申請することもできます（足りない分は次に付与される有給から差し引きます）。時間休は上限を超えて申請できません。</p>
        </aside>
        <?php
    }

    /** 「承認されると何が起きるか」の説明（§5.1.1「連携の説明」ボックス。開発用語は使わない）。 */
    private static function render_effects(string $form_key): void
    {
        $leave_business = '有給用の事業';
        foreach (BusinessRepository::all(false) as $b) {
            if (!empty($b['is_default_for_paid_leave'])) {
                $leave_business = (string) $b['business_name'];
                break;
            }
        }
        $items = [
            ApprovalTypeCatalog::PAID_LEAVE     => ['勤務表のその日が有給になります', "所定労働時間が「{$leave_business}」に自動で割り当てられます", 'その日の通勤の交通費が0円になります'],
            ApprovalTypeCatalog::LATE_EARLY     => ['勤務表のその日の備考に、遅刻・早退の記録が入ります'],
            ApprovalTypeCatalog::EXPENSE        => ['選んだ事業の経費として、月ごとの集計に入ります', '領収書は承認する人が確認できます（申請した本人・承認する人・人事だけが開けます）'],
            ApprovalTypeCatalog::OVERTIME       => ['実際の労働時間は、打刻の記録が正となります', '予定の終了時刻と実際の退勤打刻が一定時間以上ずれると、申請者と承認者に自動でお知らせが届きます'],
            ApprovalTypeCatalog::BUSINESS_TRIP  => ['承認の記録として残ります（勤務表などには反映されません）'],
            ApprovalTypeCatalog::TRIP_ALLOWANCE => ['選んだ事業の経費として、月ごとの集計に入ります'],
            ApprovalFormDefinition::CUSTOM      => ['承認の記録として残ります（勤務表などには反映されません）'],
        ][$form_key] ?? [];
        if ($items === []) {
            return;
        }
        ?>
        <aside class="ap-effects">
            <p class="ap-effects-title">この申請が承認されると</p>
            <ul>
                <?php foreach ($items as $item) : ?>
                    <li><?php echo esc_html($item); ?></li>
                <?php endforeach; ?>
            </ul>
        </aside>
        <?php
    }

    /** 承認ルートのプレビュー（§5.1.1。提出したときと同じ判定 ApprovalRouteResolver で求める）。 */
    /** @param array{ok:bool, steps?:array, message?:string} $result ApprovalService::resolve_route() の結果 */
    private static function render_route_preview(array $result): void
    {
        if (!$result['ok']) {
            echo '<p class="ap-route-error">' . esc_html($result['message']) . '</p>';
            return;
        }
        ?>
        <ol class="ap-stepper">
            <li class="ap-step is-self"><span class="ap-step-role">申請</span><span class="ap-step-name">あなた</span></li>
            <?php foreach ($result['steps'] as $s) : ?>
                <?php $u = get_userdata($s['approver_id']); ?>
                <li class="ap-step<?php echo $s['skipped'] ? ' is-skipped' : ''; ?>">
                    <span class="ap-step-role"><?php echo esc_html(ApprovalViewParts::ROLE_NAMES[$s['type']]); ?></span>
                    <span class="ap-step-name"><?php echo esc_html($u ? (string) $u->display_name : ''); ?></span>
                    <?php if ($s['skipped']) : ?>
                        <span class="ap-step-note">ご本人のため省略</span>
                    <?php elseif ($s['type'] !== ApprovalRouteResolver::SPECIFIC_USER) : ?>
                        <span class="ap-step-note">マイページの設定から自動</span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
        <p class="ap-route-note">🔒 提出した時点のルートで固定されます。承認者を変えたいときは、人事に連絡してください。</p>
        <?php
    }

    /**
     * 申請履歴タブ（§5.1.2）。
     *
     * @param array<int, array<string, mixed>> $rows ApprovalRepository::history_for_user()
     */
    private static function render_history_tab(int $user_id, array $rows): void
    {
        $withdrawn = isset($_GET['withdrawn']) ? ApprovalRepository::find_owned((int) $_GET['withdrawn'], $user_id) : null;
        if ($withdrawn !== null && (string) $withdrawn['status'] === ApprovalStateMachine::WITHDRAWN) {
            echo '<div class="ap-notice is-success" role="status">申請を取り下げました。</div>';
        }
        if ($rows === []) {
            echo '<p class="ap-empty">まだ提出した申請はありません。</p>';
            return;
        }

        $ids        = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $details    = ApprovalRepository::details_for($ids);
        $logs       = ApprovalRepository::logs_for($ids);
        $alerts     = ApprovalRepository::divergence_alerts($ids); // 5n-2：退勤打刻とのずれのアラート
        $businesses = ApprovalViewParts::business_names();
        $year = current_time('Y');
        $open = isset($_GET['open']) ? (int) $_GET['open'] : 0;
        ?>
        <ul class="ap-history">
            <?php foreach ($rows as $r) : ?>
                <?php
                $id       = (int) $r['id'];
                $status   = (string) $r['status'];
                $form_key = ApprovalFormDefinition::form_key((string) $r['type_code']);
                $input    = $details[$id]['input'] ?? [];
                $steps    = $details[$id]['steps'] ?? null;
                $log      = ApprovalHistoryPresenter::with_system_entries(ApprovalHistoryPresenter::log_entries($logs[$id] ?? []), OvertimeDivergenceCalculator::alert_log_entries($alerts[$id] ?? [], (string) ($input['target_date'] ?? '')));
                $decision = ApprovalHistoryPresenter::last_decision($logs[$id] ?? [], $status);
                $actions  = ApprovalStateMachine::allowed_actions([
                    'status' => $status, 'current_step' => (int) $r['current_step'], 'total_steps' => (int) $r['total_steps'], 'applicant_id' => (int) $r['user_id'],
                ], $user_id, null, false);
                ?>
                <li class="ap-hist st-<?php echo esc_attr($status); ?>" id="ap-hist-<?php echo esc_attr((string) $id); ?>">
                    <details<?php echo $open === $id ? ' open' : ''; ?>>
                        <summary class="ap-hist-head">
                            <?php ApprovalViewParts::status_badge($status); ?>
                            <span class="ap-hist-type"><?php echo esc_html((string) $r['type_name']); ?></span>
                            <span class="ap-hist-summary"><?php echo esc_html(ApprovalHistoryPresenter::summary($form_key, $input, $year)); ?></span>
                            <span class="ap-hist-meta">
                                <?php if ($status === ApprovalStateMachine::PENDING) : ?>
                                    <span class="ap-hist-step">ステップ <?php echo esc_html($r['current_step'] . '/' . $r['total_steps']); ?></span>
                                <?php endif; ?>
                                <span class="ap-hist-date"><?php echo esc_html($r['submitted_at'] ? mysql2date('n月j日', (string) $r['submitted_at']) . ' 提出' : ''); ?></span>
                            </span>
                        </summary>
                        <div class="ap-hist-body">
                            <?php ApprovalViewParts::decision_alert($status, $decision, true); ?>

                            <h3 class="ap-hist-h">申請内容</h3>
                            <?php ApprovalViewParts::fields(ApprovalHistoryPresenter::fields($form_key, $input, $businesses, $year), self::receipt_url($id)); ?>

                            <?php if ($steps !== null) : ?>
                                <h3 class="ap-hist-h">承認ルート</h3>
                                <?php ApprovalViewParts::progress(ApprovalHistoryPresenter::route_progress($steps, $status, (int) $r['current_step']), 'あなた'); ?>
                            <?php endif; ?>

                            <?php if ($log !== []) : ?>
                                <h3 class="ap-hist-h">承認ログ</h3>
                                <?php ApprovalViewParts::log($log, $user_id); ?>
                            <?php endif; ?>

                            <?php if (in_array(ApprovalStateMachine::SUBMIT, $actions, true) || in_array(ApprovalStateMachine::WITHDRAW, $actions, true)) : ?>
                                <div class="ap-hist-actions">
                                    <?php if (in_array(ApprovalStateMachine::SUBMIT, $actions, true)) : ?>
                                        <a class="ap-btn ap-btn-primary" href="<?php echo esc_url(self::url(['resubmit' => $id])); ?>">修正して再提出</a>
                                    <?php endif; ?>
                                    <?php if (in_array(ApprovalStateMachine::WITHDRAW, $actions, true)) : ?>
                                        <button type="button" class="ap-btn ap-btn-danger ap-withdraw-open" aria-controls="ap-withdraw-<?php echo esc_attr((string) $id); ?>">取り下げる</button>
                                    <?php endif; ?>
                                </div>
                                <?php if (in_array(ApprovalStateMachine::WITHDRAW, $actions, true)) : ?>
                                    <form class="ap-withdraw" id="ap-withdraw-<?php echo esc_attr((string) $id); ?>" data-id="<?php echo esc_attr((string) $id); ?>" hidden novalidate>
                                        <label for="ap-withdraw-comment-<?php echo esc_attr((string) $id); ?>">取り下げる理由（任意）</label>
                                        <textarea id="ap-withdraw-comment-<?php echo esc_attr((string) $id); ?>" name="comment" rows="2" maxlength="<?php echo esc_attr((string) ApprovalService::COMMENT_MAX); ?>"></textarea>
                                        <p class="ap-error" data-error-for="comment" hidden></p>
                                        <p class="ap-withdraw-note">取り下げた申請は元に戻せません。必要になったら新しく申請してください。</p>
                                        <div class="ap-withdraw-actions">
                                            <button type="submit" class="ap-btn ap-btn-danger">取り下げを確定する</button>
                                            <button type="button" class="ap-btn ap-withdraw-cancel">やめる</button>
                                        </div>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </details>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
    }
}
