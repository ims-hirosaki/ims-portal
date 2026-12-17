<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 稟議のステータスと、操作ごとの遷移・権限の判定（05_approval_workflow.md §3.2）。純粋関数（DB/WPに触れない）。
 *
 * 画面（ボタンを出すか）と処理（実行してよいか）の両方がこのクラスを使い、判定を二重に書かない。
 *
 * 決めごと：
 * ・承認・差し戻し・却下できるのは**現在のステップの承認者だけ**（§5.2。2026-12-17 ユーザー確認済み。人事の代理承認はしない）。
 *   申請者本人は自分の申請を承認・差し戻し・却下できない（ルートの決定で本人のステップは飛ばすが、念のためここでも止める）。
 * ・差し戻し・却下・管理者取消はコメント必須（§3.2・§6.5）。取り下げは任意。
 * ・提出（再提出を含む）は下書き・差し戻しからだけ。再提出は current_step = 1 から（§3.2）。
 * ・取り下げは審査中・差し戻しのときだけ、申請者本人が行う（§3.2）。
 * ・管理者取消は決裁完了のときだけ、人事管理担当者・管理者が行う（§3.2）。
 */
final class ApprovalStateMachine
{
    public const DRAFT     = 'draft';
    public const PENDING   = 'pending';
    public const REJECTED  = 'rejected';
    public const DISMISSED = 'dismissed';
    public const WITHDRAWN = 'withdrawn';
    public const CONFIRMED = 'confirmed';
    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::DRAFT, self::PENDING, self::REJECTED, self::DISMISSED, self::WITHDRAWN, self::CONFIRMED, self::CANCELLED];

    /** 画面に出すステータス名（§3.2・§5 のバッジ） */
    public const LABELS = [
        self::DRAFT     => '下書き',
        self::PENDING   => '審査中',
        self::REJECTED  => '差し戻し',
        self::DISMISSED => '却下',
        self::WITHDRAWN => '取り下げ',
        self::CONFIRMED => '決裁完了',
        self::CANCELLED => '管理者取消',
    ];

    // 操作
    public const SUBMIT   = 'submit';
    public const APPROVE  = 'approve';
    public const REJECT   = 'reject';
    public const DISMISS  = 'dismiss';
    public const WITHDRAW = 'withdraw';
    public const CANCEL   = 'cancel';

    public const ACTIONS = [self::SUBMIT, self::APPROVE, self::REJECT, self::DISMISS, self::WITHDRAW, self::CANCEL];

    /** コメントが必須の操作 */
    private const COMMENT_REQUIRED = [self::REJECT, self::DISMISS, self::CANCEL];

    /**
     * 申請者が内容を編集できるステータス（下書き・差し戻し）。
     */
    public static function is_editable(string $status): bool
    {
        return in_array($status, [self::DRAFT, self::REJECTED], true);
    }

    /**
     * 操作の可否と遷移先を判定する。
     *
     * @param array{status:string, current_step:int, total_steps:int, applicant_id:int} $approval
     * @param int|null $current_approver_id 現在のステップの承認者（'_route_snapshot' から。審査中以外は null でよい）
     * @param bool $actor_is_admin 操作する人が人事管理担当者・管理者か（管理者取消にだけ使う）
     * @param string|null $comment コメント（null を渡すとコメントの有無を見ない。ボタンを出すかの判定用）
     * @return array{ok:true, status:string, current_step:int, log_action:?string}
     *       | array{ok:false, code:string, message:string}
     */
    public static function decide(string $action, array $approval, int $actor_id, ?int $current_approver_id, bool $actor_is_admin, ?string $comment = null): array
    {
        $status    = (string) $approval['status'];
        $step      = (int) $approval['current_step'];
        $total     = (int) $approval['total_steps'];
        $applicant = (int) $approval['applicant_id'];

        if (!in_array($action, self::ACTIONS, true)) {
            return self::deny('invalid_action', '不正な操作です。');
        }

        if ($comment !== null && in_array($action, self::COMMENT_REQUIRED, true) && self::is_blank($comment)) {
            return self::deny('comment_required', 'コメントの入力が必須です。');
        }

        switch ($action) {
            case self::SUBMIT:
                if ($actor_id !== $applicant) {
                    return self::deny('forbidden', 'ご本人の申請だけ提出できます。');
                }
                if (!self::is_editable($status)) {
                    return self::deny('invalid_status', 'この申請は現在提出できる状態ではありません。');
                }
                // 承認ログ（§6.5）の操作の種類に「提出」は無いため、ログは書かない（提出日時は wp_approvals.submitted_at）。
                return self::allow(self::PENDING, 1, null);

            case self::APPROVE:
            case self::REJECT:
            case self::DISMISS:
                if ($status !== self::PENDING) {
                    return self::deny('invalid_status', 'この申請は現在審査中ではありません。');
                }
                if ($actor_id === $applicant) {
                    return self::deny('self_approval', 'ご自身の申請は承認・差し戻し・却下できません。');
                }
                if ($current_approver_id === null || $actor_id !== $current_approver_id) {
                    return self::deny('forbidden', 'この申請の現在の承認者ではないため、操作できません。');
                }
                if ($action === self::REJECT) {
                    return self::allow(self::REJECTED, $step, 'rejected');
                }
                if ($action === self::DISMISS) {
                    return self::allow(self::DISMISSED, $step, 'dismissed');
                }
                if ($step < $total) {
                    return self::allow(self::PENDING, $step + 1, 'step_approved');
                }
                return self::allow(self::CONFIRMED, $step, 'final_approved');

            case self::WITHDRAW:
                if ($actor_id !== $applicant) {
                    return self::deny('forbidden', 'ご本人の申請だけ取り下げできます。');
                }
                if (!in_array($status, [self::PENDING, self::REJECTED], true)) {
                    return self::deny('invalid_status', '審査中か差し戻し中の申請だけ取り下げできます。');
                }
                return self::allow(self::WITHDRAWN, $step, 'withdrawn');

            case self::CANCEL:
            default:
                if (!$actor_is_admin) {
                    return self::deny('forbidden', '管理者取消は人事管理担当者・管理者だけが行えます。');
                }
                if ($status !== self::CONFIRMED) {
                    return self::deny('invalid_status', '決裁完了の申請だけ取り消せます。');
                }
                return self::allow(self::CANCELLED, $step, 'cancelled');
        }
    }

    /**
     * その人がいま行える操作の一覧（ボタンを出す判定用。コメントの有無は見ない）。
     *
     * @param array{status:string, current_step:int, total_steps:int, applicant_id:int} $approval
     * @return string[]
     */
    public static function allowed_actions(array $approval, int $actor_id, ?int $current_approver_id, bool $actor_is_admin): array
    {
        return array_values(array_filter(
            self::ACTIONS,
            static fn(string $a): bool => self::decide($a, $approval, $actor_id, $current_approver_id, $actor_is_admin)['ok']
        ));
    }

    /** 空白（全角スペースを含む）だけのコメントは「未入力」とみなす。 */
    public static function is_blank(string $comment): bool
    {
        return preg_replace('/[\s\x{3000}]+/u', '', $comment) === '';
    }

    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? $status;
    }

    /** @return array{ok:true, status:string, current_step:int, log_action:?string} */
    private static function allow(string $status, int $step, ?string $log_action): array
    {
        return ['ok' => true, 'status' => $status, 'current_step' => $step, 'log_action' => $log_action];
    }

    /** @return array{ok:false, code:string, message:string} */
    private static function deny(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
