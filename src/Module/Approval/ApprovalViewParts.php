<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 申請履歴（申請者）と決裁詳細（承認者）で共通の表示部品（05 §5.1.2・§5.2.2）。
 * 表示内容の判定は ApprovalHistoryPresenter（純粋関数）。ここは HTML を出すだけ。
 */
final class ApprovalViewParts
{
    public const ROLE_NAMES = [
        ApprovalRouteResolver::FIRST_APPROVER => '確認者（直属の上長）',
        ApprovalRouteResolver::FINAL_APPROVER => '最終管理者',
        ApprovalRouteResolver::SPECIFIC_USER  => '指名された承認者',
    ];

    private const STATUS_MARKS = [
        ApprovalStateMachine::PENDING   => '● ',
        ApprovalStateMachine::REJECTED  => '↩ ',
        ApprovalStateMachine::DISMISSED => '✕ ',
        ApprovalStateMachine::CONFIRMED => '✓ ',
    ];

    public static function user_name(int $user_id): string
    {
        $u = get_userdata($user_id);
        return $u ? (string) $u->display_name : '（削除されたユーザー）';
    }

    /** ステータスのバッジ（07 §5.6 の .st-*。先頭に §5 の記号） */
    public static function status_badge(string $status): void
    {
        echo '<span class="ap-st st-' . esc_attr($status) . '">' . esc_html((self::STATUS_MARKS[$status] ?? '') . ApprovalStateMachine::label($status)) . '</span>';
    }

    /**
     * 差し戻し・却下のコメントを目立たせる枠。
     *
     * @param array{approver_id:int, comment:?string}|null $decision ApprovalHistoryPresenter::last_decision()
     * @param bool $for_applicant 申請者に見せるとき（再提出できない旨を添える）
     */
    public static function decision_alert(string $status, ?array $decision, bool $for_applicant): void
    {
        if ($decision === null) {
            return;
        }
        $dismissed = $status === ApprovalStateMachine::DISMISSED;
        ?>
        <div class="ap-alert <?php echo $dismissed ? 'is-danger' : 'is-warning'; ?>" role="note">
            <p class="ap-alert-title"><?php echo esc_html(self::user_name((int) $decision['approver_id']) . ' さんが' . ($dismissed ? '却下しました' : '差し戻しました')); ?></p>
            <p><?php echo nl2br(esc_html((string) $decision['comment'])); ?></p>
            <?php if ($dismissed && $for_applicant) : ?>
                <p class="ap-alert-note">却下された申請は再提出できません。必要なら新しく申請してください。</p>
            <?php endif; ?>
        </div>
        <?php
    }

    /** @param array<int, array{label:string, value:string}> $fields ApprovalHistoryPresenter::fields() */
    /** 領収書のプレビュー（§5.2.2。5m-1）。画像だけ画面に出し、PDF は申請内容のリンクから開く。 */
    public static function receipt_preview(array $input, string $receipt_url): void
    {
        if (!in_array((string) ($input['receipt_mime'] ?? ''), ['image/jpeg', 'image/png'], true) || ($input['receipt_file'] ?? '') === '') {
            return;
        }
        ?>
        <figure class="ap-receipt-preview">
            <a href="<?php echo esc_url($receipt_url); ?>" target="_blank" rel="noopener"><img src="<?php echo esc_url($receipt_url); ?>" alt="領収書の画像" loading="lazy"></a>
            <figcaption>領収書（クリックで大きく表示）</figcaption>
        </figure>
        <?php
    }

    public static function fields(array $fields, string $receipt_url = ''): void
    {
        ?>
        <dl class="ap-hist-fields">
            <?php foreach ($fields as $fd) : ?>
                <?php if (!empty($fd['receipt']) && $receipt_url !== '') : /* 5m-1：領収書は別タブで開く（権限は開くときに確かめる） */ ?>
                    <div><dt><?php echo esc_html($fd['label']); ?></dt><dd><a class="ap-receipt-link" href="<?php echo esc_url($receipt_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($fd['value']); ?>（開く）</a></dd></div>
                <?php else : ?>
                    <div><dt><?php echo esc_html($fd['label']); ?></dt><dd><?php echo nl2br(esc_html($fd['value'])); ?></dd></div>
                <?php endif; ?>
            <?php endforeach; ?>
        </dl>
        <?php
    }

    /**
     * 承認ルートの進み具合（ステップ図）。
     *
     * @param array<int, array{order:int, type:string, approver_id:int, state:string}> $progress ApprovalHistoryPresenter::route_progress()
     * @param string $applicant_label 先頭の「申請」に出す名前（申請者本人には「あなた」）
     */
    public static function progress(array $progress, string $applicant_label, int $viewer_id = 0): void
    {
        $notes = [
            ApprovalHistoryPresenter::STEP_DONE      => '✓ 承認済み',
            ApprovalHistoryPresenter::STEP_CURRENT   => '確認中',
            ApprovalHistoryPresenter::STEP_WAITING   => '',
            ApprovalHistoryPresenter::STEP_RETURNED  => '↩ 差し戻し',
            ApprovalHistoryPresenter::STEP_DISMISSED => '✕ 却下',
            ApprovalHistoryPresenter::STEP_SKIPPED   => 'ご本人のため省略',
        ];
        ?>
        <ol class="ap-stepper is-progress">
            <li class="ap-step is-self is-done"><span class="ap-step-role">申請</span><span class="ap-step-name"><?php echo esc_html($applicant_label); ?></span></li>
            <?php foreach ($progress as $p) : ?>
                <li class="ap-step is-<?php echo esc_attr($p['state']); ?>"<?php echo $p['state'] === ApprovalHistoryPresenter::STEP_CURRENT ? ' aria-current="step"' : ''; ?>>
                    <span class="ap-step-role"><?php echo esc_html(self::ROLE_NAMES[$p['type']] ?? ''); ?></span>
                    <span class="ap-step-name"><?php echo esc_html($p['approver_id'] === $viewer_id ? 'あなた' : self::user_name($p['approver_id'])); ?></span>
                    <?php if ($notes[$p['state']] !== '') : ?>
                        <span class="ap-step-note"><?php echo esc_html($notes[$p['state']]); ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
        <?php
    }

    /** @param array<int, array<string, mixed>> $log ApprovalHistoryPresenter::log_entries() */
    public static function log(array $log, int $viewer_id): void
    {
        if ($log === []) {
            return;
        }
        ?>
        <ol class="ap-log">
            <?php foreach ($log as $l) : ?>
                <li class="ap-log-<?php echo esc_attr((string) $l['action']); ?>">
                    <span class="ap-log-date"><?php echo esc_html(mysql2date('n月j日 H:i', (string) $l['acted_at'])); ?></span>
                    <span class="ap-log-who"><?php echo esc_html((int) $l['approver_id'] === $viewer_id ? 'あなた' : self::user_name((int) $l['approver_id'])); ?></span>
                    <span class="ap-log-action"><?php echo esc_html((string) $l['label']); ?></span>
                    <?php if ($l['comment'] !== null && $l['comment'] !== '') : ?>
                        <span class="ap-log-comment"><?php echo nl2br(esc_html((string) $l['comment'])); ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
        <?php
    }

    /** @return array<int, string> 事業ID => 事業名（使わなくなった事業も含む。過去の申請の表示用） */
    public static function business_names(): array
    {
        $out = [];
        foreach (\IMS\Module\Attendance\BusinessRepository::all(true) as $b) {
            $out[(int) $b['business_id']] = (string) $b['business_name'];
        }
        return $out;
    }
}
