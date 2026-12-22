<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 申請・承認画面の「承認待ち」タブ（05 §5.2。②承認待ち一覧・③決裁詳細）。ApprovalPage から呼ぶ。
 *
 * ・一覧（?tab=review）：自分が現在のステップの承認者になっている審査中の申請。上部に件数のカード。
 * ・決裁詳細（?tab=review&id=N）：左に申請内容・承認ルート・承認ログ、右に決裁パネル（コメント・承認・差し戻し・却下）。
 *   見られるのはその申請の承認ルートに入っている人。操作できるのは現在のステップの承認者だけ（判定は ApprovalStateMachine）。
 *
 * 要件定義書との違い：
 * ・URL は §5.2 の /portal/approval/review/ ではなく /portal/approval/?tab=review（ポータルの URL は1階層までのため。コアを変えない）。
 * ・残業の打刻乖離ボックス（§5.2.2。5n）：予定終了と実際の退勤打刻を並べる。一覧では、ずれのある残業申請の行を朱で強調する（§5.2.1）。
 * ・領収書（5m-1）：画像は申請内容の下にそのまま出す。PDF は「開く」のリンクだけ（画面の中に埋め込まない）。
 */
final class ApprovalReviewView
{
    /**
     * 「承認待ち」タブを出すか（承認者のロールを持つか、いま自分の承認待ちがある人）。
     *
     * @param array<int, array<string, mixed>> $assigned
     */
    public static function is_visible(array $assigned): bool
    {
        return current_user_can('ims_approve') || $assigned !== [];
    }

    /**
     * @param array<int, array<string, mixed>> $assigned ApprovalReviewCalculator::assigned_to() の結果
     */
    public static function render(int $user_id, array $assigned): void
    {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id > 0) {
            self::render_detail($user_id, $id);
        } else {
            self::render_list($user_id, $assigned);
        }
    }

    /** @param array<int, array<string, mixed>> $assigned */
    private static function render_list(int $user_id, array $assigned): void
    {
        $month_start = current_time('Y-m') . '-01 00:00:00';
        $next_month  = gmdate('Y-m-01 00:00:00', strtotime(current_time('Y-m') . '-01 +1 month'));
        $rejected    = ApprovalRepository::count_rejected_by($user_id);
        $decided     = ApprovalRepository::count_decided_by($user_id, $month_start, $next_month);

        self::render_result_notice($user_id);
        ?>
        <div class="ap-cards" role="list">
            <div class="ap-card is-primary" role="listitem"><span class="ap-card-label">あなたへの承認待ち</span><span class="ap-card-value"><?php echo esc_html((string) count($assigned)); ?><small>件</small></span></div>
            <div class="ap-card" role="listitem"><span class="ap-card-label">差し戻し中（あなたが差し戻したもの）</span><span class="ap-card-value"><?php echo esc_html((string) $rejected); ?><small>件</small></span></div>
            <div class="ap-card" role="listitem"><span class="ap-card-label">今月決裁した件数</span><span class="ap-card-value"><?php echo esc_html((string) $decided); ?><small>件</small></span></div>
        </div>

        <?php if ($assigned === []) : ?>
            <p class="ap-empty">いま、あなたの確認を待っている申請はありません。</p>
        <?php else : ?>
            <?php
            $details = ApprovalRepository::details_for(array_map(static fn(array $r): int => (int) $r['id'], $assigned));
            $diverge = OvertimeDivergence::for_rows($assigned, $details);
            $year = current_time('Y');
            ?>
            <ul class="ap-review-list">
                <?php foreach ($assigned as $r) : ?>
                    <?php $rid = (int) $r['id']; $is_alert = !empty($diverge[$rid]['divergent']); ?>
                    <li class="ap-review-row<?php echo $is_alert ? ' is-alert' : ''; ?>">
                        <span class="ap-review-who"><?php echo get_avatar((int) $r['user_id'], 28, '', '', ['class' => 'ap-avatar']); ?><?php echo esc_html(ApprovalViewParts::user_name((int) $r['user_id'])); ?></span>
                        <span class="ap-review-type"><?php echo esc_html((string) $r['type_name']); ?></span>
                        <span class="ap-review-summary"><?php echo esc_html(ApprovalHistoryPresenter::summary(ApprovalFormDefinition::form_key((string) $r['type_code']), $details[$rid]['input'] ?? [], $year)); ?><?php if ($is_alert) : ?><span class="ap-review-alert">⚠ 退勤打刻とずれ <?php echo esc_html(OvertimeDivergenceCalculator::diff_label((int) $diverge[$rid]['diff'])); ?></span><?php endif; ?></span>
                        <span class="ap-review-step">ステップ <?php echo esc_html($r['current_step'] . '/' . $r['total_steps']); ?></span>
                        <span class="ap-review-date"><?php echo esc_html(mysql2date('n月j日', (string) $r['submitted_at'])); ?> 提出</span>
                        <a class="ap-btn ap-btn-primary ap-btn-small" href="<?php echo esc_url(ApprovalPage::url(['tab' => 'review', 'id' => $rid])); ?>">確認・決裁</a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="ap-footnote">ここには、あなたが承認者になっている申請が出ます。承認者は、申請した人のマイページの設定（確認者・最終管理者）か、承認ルートでの指名で決まり、申請を提出した時点で固定されます。</p>
        <?php
    }

    /** 決裁のあとに一覧へ戻ったときのお知らせ。 */
    private static function render_result_notice(int $user_id): void
    {
        $id = isset($_GET['decided']) ? (int) $_GET['decided'] : 0;
        if ($id <= 0) {
            return;
        }
        $row = ApprovalRepository::find($id);
        if ($row === null || !ApprovalReviewCalculator::can_view(ApprovalRepository::route_snapshot($id), $user_id)) {
            return;
        }
        $messages = [
            ApprovalStateMachine::PENDING   => '承認しました。次の承認者に回りました。',
            ApprovalStateMachine::CONFIRMED => '承認しました。この申請は決裁完了です。',
            ApprovalStateMachine::REJECTED  => '差し戻しました。申請者が直して再提出すると、また最初から承認が始まります。',
            ApprovalStateMachine::DISMISSED => '却下しました。',
        ];
        $msg = $messages[(string) $row['status']] ?? '';
        if ($msg !== '') {
            echo '<div class="ap-notice is-success" role="status">' . esc_html($msg) . '</div>';
        }
    }

    private static function render_detail(int $user_id, int $id): void
    {
        $row   = ApprovalRepository::find_with_type($id);
        $steps = $row !== null ? ApprovalRepository::route_snapshot($id) : null;
        $back  = ApprovalPage::url(['tab' => 'review']);
        if ($row === null || (string) $row['status'] === ApprovalStateMachine::DRAFT || !ApprovalReviewCalculator::can_view($steps, $user_id)) {
            echo '<div class="ap-notice is-error" role="alert">この申請は表示できません（承認者になっていないか、申請が見つかりません）。</div>';
            echo '<p><a class="ap-back" href="' . esc_url($back) . '">← 承認待ちの一覧へ</a></p>';
            return;
        }

        $status   = (string) $row['status'];
        $step     = (int) $row['current_step'];
        $total    = (int) $row['total_steps'];
        $current  = ApprovalRouteResolver::approver_at((array) $steps, $step);
        $form_key = ApprovalFormDefinition::form_key((string) $row['type_code']);
        $input    = ApprovalRepository::details_for([$id])[$id]['input'] ?? [];
        $logs     = ApprovalRepository::logs_for([$id])[$id] ?? [];
        $actions  = ApprovalStateMachine::allowed_actions(
            ['status' => $status, 'current_step' => $step, 'total_steps' => $total, 'applicant_id' => (int) $row['user_id']],
            $user_id,
            $current,
            false
        );
        $can_decide = in_array(ApprovalStateMachine::APPROVE, $actions, true);
        $applicant  = ApprovalViewParts::user_name((int) $row['user_id']);
        $year       = current_time('Y');
        ?>
        <p><a class="ap-back" href="<?php echo esc_url($back); ?>">← 承認待ちの一覧へ</a></p>
        <div class="ap-review-detail">
            <div class="ap-review-main">
                <header class="ap-review-head">
                    <?php echo get_avatar((int) $row['user_id'], 40, '', '', ['class' => 'ap-avatar']); ?>
                    <div>
                        <p class="ap-review-head-name"><?php echo esc_html($applicant); ?> さんの<?php echo esc_html((string) $row['type_name']); ?></p>
                        <p class="ap-review-head-meta">
                            <?php ApprovalViewParts::status_badge($status); ?>
                            <span><?php echo esc_html(mysql2date('n月j日 H:i', (string) $row['submitted_at'])); ?> 提出</span>
                            <span>申請番号 <?php echo esc_html((string) $id); ?></span>
                        </p>
                    </div>
                </header>

                <?php ApprovalViewParts::decision_alert($status, ApprovalHistoryPresenter::last_decision($logs, $status), false); ?>

                <?php $notes = $status === ApprovalStateMachine::PENDING ? array_merge(PaidLeaveGuard::review_notes((int) $row['user_id'], (string) $form_key, $input, (int) $id), AttendanceRecordLinkage::review_notes((int) $row['user_id'], (string) $form_key, $input)) : []; ?>
                <?php if ($notes !== []) : ?>
                    <div class="ap-notice is-warning ap-review-notes" role="alert">
                        <p class="ap-notice-title">承認する前に確認してください</p>
                        <?php foreach ($notes as $note) : ?>
                            <p><?php echo esc_html($note); ?></p>
                        <?php endforeach; ?>
                        <p><?php echo esc_html(PaidLeaveCheck::REVIEW_GUIDANCE); ?></p>
                    </div>
                <?php endif; ?>
                <?php // 有給の残日数が足りない申請（止めない。09 §6・5z-9）。決裁の時点の残日数で見る ?>
                <?php $balance = $status === ApprovalStateMachine::PENDING && $form_key === ApprovalTypeCatalog::PAID_LEAVE ? PaidLeaveGuard::balance_warning((int) $row['user_id'], $input, (int) $id, true) : null; ?>
                <?php if ($balance !== null) : ?>
                    <div class="ap-notice is-warning" role="status">
                        <p class="ap-notice-title">有給の残日数が足りません</p>
                        <p><?php echo esc_html($balance); ?></p>
                    </div>
                <?php endif; ?>

                <h2 class="ap-hist-h">申請内容</h2>
                <?php ApprovalViewParts::fields(ApprovalHistoryPresenter::fields($form_key, $input, ApprovalViewParts::business_names(), $year), ApprovalPage::receipt_url($id)); ?>
                <?php ApprovalViewParts::receipt_preview($input, ApprovalPage::receipt_url($id)); ?>
                <?php ApprovalViewParts::divergence_box(OvertimeDivergence::for_rows([$row], [$id => ['input' => $input]])[$id] ?? null, OvertimeDivergence::threshold()); ?>

                <h2 class="ap-hist-h">承認ルート</h2>
                <?php ApprovalViewParts::progress(ApprovalHistoryPresenter::route_progress((array) $steps, $status, $step), $applicant, $user_id); ?>

                <?php $log = ApprovalHistoryPresenter::with_system_entries(ApprovalHistoryPresenter::log_entries($logs), OvertimeDivergenceCalculator::alert_log_entries(ApprovalRepository::divergence_alerts([$id])[$id] ?? [], (string) ($input['target_date'] ?? ''))); ?>
                <?php if ($log !== []) : ?>
                    <h2 class="ap-hist-h">承認ログ</h2>
                    <?php ApprovalViewParts::log($log, $user_id); ?>
                <?php endif; ?>
            </div>

            <aside class="ap-review-panel" aria-label="決裁">
                <?php if ($can_decide) : ?>
                    <?php $after = ApprovalReviewCalculator::after_approve((array) $steps, $step, $total); ?>
                    <form class="ap-decide" id="ap-decide" data-id="<?php echo esc_attr((string) $id); ?>" data-step="<?php echo esc_attr((string) $step); ?>" data-submitted-at="<?php echo esc_attr((string) $row['submitted_at']); ?>" novalidate>
                        <h2 class="ap-decide-title">決裁（ステップ <?php echo esc_html($step . '/' . $total); ?>）</h2>
                        <label for="ap-decide-comment" class="ap-decide-label">コメント</label>
                        <textarea id="ap-decide-comment" name="comment" rows="4" maxlength="<?php echo esc_attr((string) ApprovalService::COMMENT_MAX); ?>" aria-describedby="ap-decide-comment-hint"></textarea>
                        <p class="ap-decide-hint" id="ap-decide-comment-hint">承認するときは任意です。差し戻し・却下のときは必須です。</p>
                        <p class="ap-error" data-error-for="comment" hidden></p>
                        <p class="ap-error ap-error-form" data-error-for="_form" hidden></p>

                        <div class="ap-decide-option">
                            <button type="submit" class="ap-btn ap-btn-success" data-action="approve">✓ 承認する<?php echo $after['is_final'] ? '（決裁完了）' : '（次のステップへ）'; ?></button>
                            <p class="ap-decide-desc">
                                <?php if ($after['is_final']) : ?>
                                    これが最後の承認です。この申請は決裁完了になります。
                                <?php else : ?>
                                    次は <?php echo esc_html(ApprovalViewParts::user_name((int) $after['next_approver_id'])); ?> さん（ステップ <?php echo esc_html($after['next_step'] . '/' . $total); ?>）の確認に進みます。
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="ap-decide-option">
                            <button type="submit" class="ap-btn ap-btn-warn" data-action="reject">↩ 差し戻す（修正を依頼）</button>
                            <p class="ap-decide-desc"><?php echo esc_html($applicant); ?> さんに戻ります。直して再提出でき、承認は最初からやり直しになります。</p>
                        </div>
                        <div class="ap-decide-option">
                            <button type="submit" class="ap-btn ap-btn-danger" data-action="dismiss">✕ 却下する（再申請不可）</button>
                            <p class="ap-decide-desc">この申請はここで終わりです。同じ申請は再提出できません（新しく申請することはできます）。</p>
                        </div>
                    </form>
                <?php else : ?>
                    <div class="ap-decide is-readonly">
                        <h2 class="ap-decide-title">決裁</h2>
                        <p>
                            <?php if ($status === ApprovalStateMachine::PENDING) : ?>
                                いまは <?php echo esc_html($current !== null ? ApprovalViewParts::user_name($current) : '（不明）'); ?> さんの確認待ちです。あなたが操作できる段階ではありません。
                            <?php else : ?>
                                この申請は「<?php echo esc_html(ApprovalStateMachine::label($status)); ?>」です。操作はありません。
                            <?php endif; ?>
                        </p>
                    </div>
                <?php endif; ?>
            </aside>
        </div>
        <?php
    }
}
