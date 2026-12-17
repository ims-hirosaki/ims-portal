<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * wp_expense_claims（05 §6.6。Phase 5m-2）の読み書き。行は消さない（取消は is_cancelled = 1）。
 */
final class ExpenseClaimRepository
{
    /** @return int|null 作った行の ID（失敗したら null） */
    public static function insert(int $approval_id, int $user_id, int $business_id, string $target_year_month, int $amount, string $claim_type): ?int
    {
        global $wpdb;
        $ok = $wpdb->insert(Schema::expense_claims_table(), [
            'approval_id'       => $approval_id,
            'user_id'           => $user_id,
            'business_id'       => $business_id,
            'target_year_month' => $target_year_month,
            'amount'            => $amount,
            'claim_type'        => $claim_type,
            'is_cancelled'      => 0,
            'created_at'        => current_time('mysql'),
        ]);
        return $ok !== false && (int) $wpdb->insert_id > 0 ? (int) $wpdb->insert_id : null;
    }

    /** 管理者取消（§4.2①）。まだ有効な、その申請の行だけを「取消」にする。1行変われば true。 */
    public static function cancel(int $claim_id, int $approval_id): bool
    {
        global $wpdb;
        $n = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Schema::expense_claims_table() . ' SET is_cancelled = 1 WHERE id = %d AND approval_id = %d AND is_cancelled = 0',
            $claim_id,
            $approval_id
        ));
        return $n === 1;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $claim_id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Schema::expense_claims_table() . ' WHERE id = %d', $claim_id), ARRAY_A);
        return is_array($row) ? $row : null;
    }
}
