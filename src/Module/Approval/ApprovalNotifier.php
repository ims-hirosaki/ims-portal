<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Support\Google\ChatNotifier;
use IMS\Support\Google\ChatRetryTarget;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 稟議の Google Chat 通知（05 §4.3）。提出（ims_approval_submitted）・決裁（ims_approval_decided）・
 * 管理者取消（ims_approval_cancelled。5l-3）につなぐ。
 *
 * ・新規申請・再提出 → 第1ステップの承認者／途中の承認 → 次の承認者／決裁完了・差し戻し・却下・管理者取消 → 申請者。
 * ・送り先のルームは種類ごとの通知先、無ければ共通の通知先（ApprovalNotifySettings）。どちらも無ければ送らない。
 * ・ベストエフォート：送れなくても申請・決裁は終わっている。失敗時の再送（WP-Cron・最大3回）と記録は ChatNotifier。
 *   ここで例外が起きても画面の処理を止めないよう、まるごと受け止めて記録だけする。
 * ・Gmail での代わりの送信（§2.3 Tier 2）は、Google のサービスアカウント（06）ができてから
 *   `ims_chat_notify_failed` につなぐ。
 */
final class ApprovalNotifier
{
    public static function init(): void
    {
        ChatNotifier::init(); // 再送のフック（打刻モジュールと同じもの。二重に登録しても1回になる）
        add_filter(ChatNotifier::RESOLVE_FILTER, [self::class, 'resolve_retry_webhook'], 10, 3);
        add_action('ims_approval_submitted', [self::class, 'on_submitted'], 10, 2);
        add_action('ims_approval_decided', [self::class, 'on_decided'], 10, 4);
        add_action('ims_approval_cancelled', [self::class, 'on_cancelled'], 10, 2);
        add_action('ims_approval_linkage_failed', [self::class, 'on_linkage_failed'], 10, 2);
    }

    public static function on_submitted($approval_id, $first_approver_id): void
    {
        self::safely(static function () use ($approval_id, $first_approver_id): void {
            $row = ApprovalRepository::find_with_type((int) $approval_id);
            if ($row === null || (int) $first_approver_id <= 0) {
                return;
            }
            $logs = ApprovalRepository::logs_for([(int) $approval_id])[(int) $approval_id] ?? [];
            $submissions = count(array_filter($logs, static fn(array $l): bool => $l['action'] === 'submitted'));
            self::send($row, ApprovalNotificationBuilder::SUBMITTED, [
                'recipient' => ApprovalViewParts::user_name((int) $first_approver_id),
                'url'       => ApprovalPage::url(['tab' => 'review', 'id' => (int) $approval_id]),
                'step'      => 1,
                'total'     => (int) $row['total_steps'],
                'resubmit'  => $submissions > 1,
            ]);
        });
    }

    public static function on_decided($approval_id, $log_action, $actor_id, $next_approver_id = null): void
    {
        self::safely(static function () use ($approval_id, $log_action, $actor_id, $next_approver_id): void {
            $id  = (int) $approval_id;
            $row = ApprovalRepository::find_with_type($id);
            if ($row === null) {
                return;
            }
            $actor = ApprovalViewParts::user_name((int) $actor_id);
            $applicant = ApprovalViewParts::user_name((int) $row['user_id']);

            if ($log_action === ApprovalNotificationBuilder::STEP_APPROVED) {
                if ((int) $next_approver_id <= 0) {
                    return;
                }
                self::send($row, $log_action, [
                    'recipient' => ApprovalViewParts::user_name((int) $next_approver_id),
                    'actor'     => $actor,
                    'url'       => ApprovalPage::url(['tab' => 'review', 'id' => $id]),
                    'step'      => (int) $row['current_step'],
                    'total'     => (int) $row['total_steps'],
                ]);
                return;
            }
            if (!in_array($log_action, [ApprovalNotificationBuilder::FINAL_APPROVED, ApprovalNotificationBuilder::REJECTED, ApprovalNotificationBuilder::DISMISSED], true)) {
                return;
            }
            $comment = null;
            foreach (array_reverse(ApprovalRepository::logs_for([$id])[$id] ?? []) as $l) {
                if ($l['action'] === $log_action) {
                    $comment = $l['comment'];
                    break;
                }
            }
            self::send($row, $log_action, [
                'recipient' => $applicant,
                'actor'     => $actor,
                'comment'   => $comment,
                'url'       => $log_action === ApprovalNotificationBuilder::REJECTED
                    ? ApprovalPage::url(['resubmit' => $id])
                    : ApprovalPage::url(['tab' => 'history', 'open' => $id]),
            ]);
        });
    }

    /** 管理者取消 → 申請者（取消の理由と、勤怠を元に戻したかどうか）。 */
    public static function on_cancelled($approval_id, $actor_id): void
    {
        self::safely(static function () use ($approval_id, $actor_id): void {
            $id  = (int) $approval_id;
            $row = ApprovalRepository::find_with_type($id);
            if ($row === null || (string) $row['status'] !== ApprovalStateMachine::CANCELLED) {
                return;
            }
            $comment = null;
            foreach (array_reverse(ApprovalRepository::logs_for([$id])[$id] ?? []) as $l) {
                if ($l['action'] === ApprovalNotificationBuilder::CANCELLED) {
                    $comment = $l['comment'];
                    break;
                }
            }
            self::send($row, ApprovalNotificationBuilder::CANCELLED, [
                'recipient' => ApprovalViewParts::user_name((int) $row['user_id']),
                'actor'     => ApprovalViewParts::user_name((int) $actor_id),
                'comment'   => $comment,
                'restored'  => ApprovalAdminPresenter::cancel_effects(ApprovalRepository::rollback_snapshot($id)) !== [],
                'url'       => ApprovalPage::url(['tab' => 'history', 'open' => $id]),
            ]);
        });
    }

    /**
     * 決裁の連動・取消の巻き戻しに失敗した → 人事・管理者に1回知らせる（A21）。
     * 送り先は、その申請の種類の通知先（無ければ共通の通知先）。未設定なら送らない（記録は残っている）。
     *
     * @param mixed $approval_id
     * @param mixed $record LinkageFailure::record()
     */
    public static function on_linkage_failed($approval_id, $record): void
    {
        self::safely(static function () use ($approval_id, $record): void {
            $id  = (int) $approval_id;
            $row = ApprovalRepository::find_with_type($id);
            if ($row === null || !is_array($record)) {
                return;
            }
            $url = ApprovalNotifySettings::webhook_for((int) $row['approval_type_id']);
            if ($url === '') {
                return;
            }
            $text = ApprovalNotificationBuilder::linkage_failed([
                'approval_id' => $id,
                'applicant'   => ApprovalViewParts::user_name((int) $row['user_id']),
                'type_name'   => (string) $row['type_name'],
                'operation'   => (string) ($record['operation'] ?? LinkageFailure::CONFIRM),
                'actor'       => ApprovalViewParts::user_name((int) ($record['actor_id'] ?? 0)),
                'error'       => (string) ($record['message'] ?? ''),
                'at'          => (string) ($record['at'] ?? ''),
                'url'         => AdminApprovalsPage::url(['id' => $id]),
            ]);
            ChatNotifier::notify($url, $text, ChatRetryTarget::make(ChatRetryTarget::APPROVAL_TYPE, (int) $row['approval_type_id']));
        });
    }

    /** @param array<string, mixed> $row ApprovalRepository::find_with_type() */
    private static function send(array $row, string $event, array $data): void
    {
        $url = ApprovalNotifySettings::webhook_for((int) $row['approval_type_id']);
        if ($url === '') {
            return; // 通知先が未設定なら送らない
        }
        $id    = (int) $row['id'];
        $input = ApprovalRepository::details_for([$id])[$id]['input'] ?? [];
        $text  = ApprovalNotificationBuilder::build($event, $data + [
            'applicant' => ApprovalViewParts::user_name((int) $row['user_id']),
            'type_name' => (string) $row['type_name'],
            'summary'   => ApprovalHistoryPresenter::summary(ApprovalFormDefinition::form_key((string) $row['type_code']), $input, current_time('Y')),
        ]);
        // 再送の予約には URL ではなく「どの申請の種類か」だけを入れる（A20）
        ChatNotifier::notify($url, $text, ChatRetryTarget::make(ChatRetryTarget::APPROVAL_TYPE, (int) $row['approval_type_id']));
    }

    /**
     * 再送の直前に、稟議の通知先 URL を設定から取り直す（ChatNotifier::RESOLVE_FILTER。A20）。
     *
     * @param mixed $url
     * @param mixed $kind
     * @param mixed $id
     */
    public static function resolve_retry_webhook($url, $kind, $id): string
    {
        if ($kind !== ChatRetryTarget::APPROVAL_TYPE) {
            return (string) $url;
        }
        return ApprovalNotifySettings::webhook_for((int) $id);
    }

    private static function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            error_log('[IMS Portal] 稟議の通知でエラーが起きました（申請・決裁は完了しています）：' . $e->getMessage());
        }
    }
}
