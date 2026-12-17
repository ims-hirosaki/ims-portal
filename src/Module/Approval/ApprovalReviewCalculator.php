<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 承認者向け画面（05 §5.2）の判定。純粋関数（DB/WPに触れない）。
 *
 * ・承認待ち：審査中で、提出時に固定した承認ルート（'_route_snapshot'）の現在のステップの承認者が自分のもの。
 * ・決裁詳細を見られるのは、その申請の承認ルートに入っている人（本人のため省略したステップは除く）。
 *   操作できるのは現在のステップの承認者だけ（判定は ApprovalStateMachine）。
 * ・各ボタンを押すとどうなるかを、平易な言葉で返す（§5.2.2）。
 */
final class ApprovalReviewCalculator
{
    /**
     * 自分が現在のステップの承認者になっている審査中の申請だけを残す（並びは保つ）。
     *
     * @param array<int, array{status:string, current_step:int|string, steps:?array}> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function assigned_to(array $rows, int $user_id): array
    {
        return array_values(array_filter($rows, static function (array $r) use ($user_id): bool {
            return (string) $r['status'] === ApprovalStateMachine::PENDING
                && is_array($r['steps'])
                && ApprovalRouteResolver::approver_at($r['steps'], (int) $r['current_step']) === $user_id;
        }));
    }

    /**
     * 決裁詳細を見てよいか（承認ルートに入っている人。省略したステップの人は含めない）。
     *
     * @param array<int, array{approver_id:int, skipped:bool}>|null $steps
     */
    public static function can_view(?array $steps, int $user_id): bool
    {
        return is_array($steps) && in_array($user_id, ApprovalRouteResolver::approvers($steps), true);
    }

    /**
     * 承認したら次に誰へ回るか。最後のステップなら null（決裁完了になる）。
     *
     * @param array<int, array{approver_id:int, skipped:bool}> $steps
     * @return array{is_final:bool, next_approver_id:?int, next_step:?int}
     */
    public static function after_approve(array $steps, int $current_step, int $total_steps): array
    {
        if ($current_step >= $total_steps) {
            return ['is_final' => true, 'next_approver_id' => null, 'next_step' => null];
        }
        return ['is_final' => false, 'next_approver_id' => ApprovalRouteResolver::approver_at($steps, $current_step + 1), 'next_step' => $current_step + 1];
    }
}
