<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 経費精算・出張手当の決裁完了で作る事業別経費の記録（05 §4.1①・§6.6。Phase 5m-2）。純粋関数（DB/WPに触れない）。
 *
 * 決めごと（2026-12-17 ユーザー確認済み）：どの月の経費かは**月度**（給与の締め日で区切る。勤怠・交通費と同じ）。
 * 経費精算は発生日（expense_date）、出張手当は対象期間の終了日（period_end）で決める。月度への変換は呼び出し側
 * （SalaryCycleSettings::year_month_for_date）が行い、ここでは「どの日で決めるか」までを返す。
 */
final class ExpenseClaimCalculator
{
    /** 申請の種類 => [claim_type, 金額の項目, 月度を決める日の項目] */
    private const SOURCES = [
        ApprovalTypeCatalog::EXPENSE        => ['expense', 'amount', 'expense_date'],
        ApprovalTypeCatalog::TRIP_ALLOWANCE => ['trip_allowance', 'allowance_amount', 'period_end'],
    ];

    public static function is_target(string $type_code): bool
    {
        return isset(self::SOURCES[$type_code]);
    }

    /**
     * 申請の入力から記録の中身を作る。対象外の種類は null、入力が読めなければ ok:false。
     *
     * @param array<string, string> $input
     * @return array{ok:true, claim_type:string, business_id:int, amount:int, date:string}|array{ok:false, message:string}|null
     */
    public static function claim(string $type_code, array $input): ?array
    {
        $src = self::SOURCES[$type_code] ?? null;
        if ($src === null) {
            return null;
        }
        [$claim_type, $amount_key, $date_key] = $src;
        $business = (string) ($input['business_id'] ?? '');
        $amount   = (string) ($input[$amount_key] ?? '');
        $date     = (string) ($input[$date_key] ?? '');
        if (!ctype_digit($business) || (int) $business <= 0) {
            return ['ok' => false, 'message' => '申請内容（紐付け事業）が読み取れないため、経費に記録できません。管理者に連絡してください。'];
        }
        if (!ctype_digit($amount)) {
            return ['ok' => false, 'message' => '申請内容（金額）が読み取れないため、経費に記録できません。管理者に連絡してください。'];
        }
        if (!self::is_date($date)) {
            return ['ok' => false, 'message' => '申請内容（日付）が読み取れないため、経費に記録できません。管理者に連絡してください。'];
        }
        return ['ok' => true, 'claim_type' => $claim_type, 'business_id' => (int) $business, 'amount' => (int) $amount, 'date' => $date];
    }

    /** 元に戻す記録（'_rollback_snapshot'）。取消では claim_id の行を「取消」にする。 */
    public static function rollback_snapshot(int $claim_id, array $claim, string $target_year_month): string
    {
        return (string) json_encode([
            'version'           => 1,
            'type'              => 'expense_claim',
            'claim_id'          => $claim_id,
            'claim_type'        => (string) $claim['claim_type'],
            'business_id'       => (int) $claim['business_id'],
            'amount'            => (int) $claim['amount'],
            'target_year_month' => $target_year_month,
        ], JSON_UNESCAPED_UNICODE);
    }

    private static function is_date(string $d): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
