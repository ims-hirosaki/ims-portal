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
 * ・ボタンは「下書き保存」。「提出する」は 5f-2 で足す。
 * 申請履歴タブは 5g で作る。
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
            'pageUrl' => self::url(),
        ]);
    }

    public static function render(): void
    {
        $user_id = get_current_user_id();
        $tab     = isset($_GET['tab']) && sanitize_key(wp_unslash((string) $_GET['tab'])) === 'history' ? 'history' : 'new';

        Layout::render_header('申請・承認');
        ?>
        <div class="ap-wrap">
            <h1 class="ap-title">申請・承認</h1>
            <nav class="ap-tabs" aria-label="表示の切り替え">
                <a class="ap-tab<?php echo $tab === 'new' ? ' is-current' : ''; ?>" href="<?php echo esc_url(self::url()); ?>"<?php echo $tab === 'new' ? ' aria-current="page"' : ''; ?>>新規申請</a>
                <a class="ap-tab<?php echo $tab === 'history' ? ' is-current' : ''; ?>" href="<?php echo esc_url(self::url(['tab' => 'history'])); ?>"<?php echo $tab === 'history' ? ' aria-current="page"' : ''; ?>>申請履歴</a>
            </nav>
            <?php
            if ($tab === 'history') {
                echo '<p class="ap-empty">申請履歴は準備中です。</p>';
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
        $current_type = $draft !== null ? (int) $draft['approval_type_id'] : 0;
        $saved = isset($_GET['saved']);
        $submitted = isset($_GET['submitted']) ? ApprovalRepository::find_owned((int) $_GET['submitted'], $user_id) : null;
        ?>
        <?php if ($submitted !== null && (string) $submitted['status'] === ApprovalStateMachine::PENDING) : ?>
            <?php $first = ApprovalRouteResolver::approver_at(ApprovalRepository::route_snapshot((int) $submitted['id']) ?? [], 1); ?>
            <?php $first_user = $first !== null ? get_userdata($first) : false; ?>
            <div class="ap-notice is-success" role="status">
                提出しました。<?php echo $first_user ? esc_html((string) $first_user->display_name) . ' さんの確認を待っています。' : ''; ?>
            </div>
        <?php elseif ($saved && $draft !== null) : ?>
            <div class="ap-notice is-success" role="status">下書きを保存しました。</div>
        <?php elseif ($draft_id > 0 && $draft === null) : ?>
            <div class="ap-notice is-error" role="alert">その下書きは開けません（提出済みか、削除されています）。</div>
        <?php endif; ?>

        <?php if ($drafts !== []) : ?>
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

        <?php if ($types === []) : ?>
            <p class="ap-empty">いま申請できる種類がありません。人事に問い合わせてください。</p>
            <?php return; ?>
        <?php endif; ?>

        <?php
        $trips      = ApprovalRepository::linkable_trips($user_id);
        $businesses = BusinessRepository::all(false);
        ?>
        <form class="ap-form" id="ap-form" novalidate data-draft-id="<?php echo esc_attr($draft !== null ? (string) $draft['id'] : ''); ?>">
            <div class="ap-type-row">
                <label for="ap-type" class="ap-type-label">申請の種類</label>
                <select id="ap-type" class="ap-type-select" name="approval_type_id">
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
                        <?php self::render_field($form_key, $name, $def, $current_type > 0 && self::form_of($types, $current_type) === $form_key ? ($values[$name] ?? '') : '', $trips, $businesses); ?>
                    <?php endforeach; ?>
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
                <button type="submit" class="ap-btn ap-btn-primary" id="ap-submit" data-action="submit">提出する</button>
                <button type="submit" class="ap-btn" id="ap-save-draft" data-action="draft">下書き保存</button>
                <span class="ap-actions-note" id="ap-submit-blocked" hidden>承認ルートが決まらないため提出できません。下書きとして保存はできます。</span>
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

    /** @param array{id:int, status:string, trip_start_date:string, trip_end_date:string, destination:string} $tr */
    private static function trip_label(array $tr): string
    {
        $period = $tr['trip_start_date'] !== '' ? mysql2date('n/j', $tr['trip_start_date']) . '〜' . mysql2date('n/j', $tr['trip_end_date'] ?: $tr['trip_start_date']) : '';
        return trim("{$period} {$tr['destination']}") . '（' . ApprovalStateMachine::label($tr['status']) . '）';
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
        $type_names = [
            ApprovalRouteResolver::FIRST_APPROVER => '確認者（直属の上長）',
            ApprovalRouteResolver::FINAL_APPROVER => '最終管理者',
            ApprovalRouteResolver::SPECIFIC_USER  => '指名された承認者',
        ];
        ?>
        <ol class="ap-stepper">
            <li class="ap-step is-self"><span class="ap-step-role">申請</span><span class="ap-step-name">あなた</span></li>
            <?php foreach ($result['steps'] as $s) : ?>
                <?php $u = get_userdata($s['approver_id']); ?>
                <li class="ap-step<?php echo $s['skipped'] ? ' is-skipped' : ''; ?>">
                    <span class="ap-step-role"><?php echo esc_html($type_names[$s['type']]); ?></span>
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
}
