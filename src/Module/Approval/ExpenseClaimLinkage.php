<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\SalaryCycleSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 経費精算・出張手当の決裁完了で事業別経費に記録し、管理者取消で「取消」にする（05 §4.1①・§4.2①・§6.6。Phase 5m-2）。
 *
 * ・ims_approval_confirm_linkage … 決裁と同じトランザクションの中で wp_expense_claims に1行作り、その行の ID を
 *   '_rollback_snapshot' に残す。どちらかに失敗したら決裁ごと取り消す。
 * ・ims_approval_cancel_linkage … その行を is_cancelled = 1 にする（記録は消さない）。
 * 勤怠の提出状況では止めない（勤怠の記録ではないため）。中身の計算は ExpenseClaimCalculator。
 */
final class ExpenseClaimLinkage
{
    public static function init(): void
    {
        add_filter('ims_approval_confirm_linkage', [self::class, 'filter_confirm_linkage'], 10, 2);
        add_filter('ims_approval_cancel_linkage', [self::class, 'filter_cancel_linkage'], 10, 2);
    }

    /**
     * @param true|\WP_Error       $result
     * @param array<string, mixed> $approval 決裁直前の wp_approvals の行
     * @return true|\WP_Error
     */
    public static function filter_confirm_linkage($result, array $approval)
    {
        if ($result !== true) {
            return $result;
        }
        $id  = (int) ($approval['id'] ?? 0);
        $row = ApprovalRepository::find_with_type($id);
        $type_code = $row !== null ? (string) $row['type_code'] : '';
        if (!ExpenseClaimCalculator::is_target($type_code)) {
            return true;
        }
        $claim = ExpenseClaimCalculator::claim($type_code, ApprovalRepository::input_meta($id));
        if ($claim === null || !$claim['ok']) {
            return new \WP_Error('linkage_failed', $claim['message'] ?? '経費に記録できません。管理者に連絡してください。');
        }
        $user_id = (int) $approval['user_id'];
        $ym      = SalaryCycleSettings::year_month_for_date($claim['date']);
        $claim_id = ExpenseClaimRepository::insert($id, $user_id, $claim['business_id'], $ym, $claim['amount'], $claim['claim_type']);
        if ($claim_id === null || !ApprovalRepository::save_rollback_snapshot($id, ExpenseClaimCalculator::rollback_snapshot($claim_id, $claim, $ym))) {
            return new \WP_Error('linkage_failed', '決裁に伴う処理に失敗したため、承認を取り消しました。管理者に連絡してください。');
        }
        return true;
    }

    /**
     * @param true|\WP_Error       $result
     * @param array<string, mixed> $approval 取消直前の wp_approvals の行
     * @return true|\WP_Error
     */
    public static function filter_cancel_linkage($result, array $approval)
    {
        if ($result !== true) {
            return $result;
        }
        $id       = (int) ($approval['id'] ?? 0);
        $snapshot = json_decode((string) ApprovalRepository::rollback_snapshot($id), true);
        if (!is_array($snapshot) || ($snapshot['type'] ?? '') !== 'expense_claim') {
            return true;
        }
        if (!ExpenseClaimRepository::cancel((int) ($snapshot['claim_id'] ?? 0), $id)) {
            return new \WP_Error('linkage_failed', '経費の記録を取消にできなかったため、取消をやめました。管理者に連絡してください。');
        }
        return true;
    }
}
