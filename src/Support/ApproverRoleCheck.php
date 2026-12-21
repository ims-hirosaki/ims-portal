<?php

declare(strict_types=1);

namespace IMS\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 確認者（第1承認者）・最終承認者（第2承認者）が、実際に承認できる人かどうかの判定（5x。01 §3.3・03 §4.2）。
 *
 * ユーザー編集画面は権限の足りない人を確認者に選べないが、社員 CSV の取り込みは権限グループを変えられないため、
 * 「一般社員のままの確認者」ができてしまい、月次勤怠のチェック承認が止まる。ここでその状態を見つけて文にする。
 * 純粋関数（WordPress に触れない）。ユーザーの情報を集めるのは UserRepository::approver_problem()。
 */
final class ApproverRoleCheck
{
    public const FIRST = 'first';
    public const FINAL = 'final';

    /** 確認者に要る権限（承認者以上）。 */
    public const FIRST_CAP = 'ims_approve';

    /** 最終承認者に要る権限（人事管理担当者以上）。 */
    public const FINAL_CAP = 'ims_manage_users';

    public static function required_cap(string $kind): string
    {
        return $kind === self::FINAL ? self::FINAL_CAP : self::FIRST_CAP;
    }

    /**
     * 承認者として使えないときの理由の文。使えるなら null。
     *
     * @param array{name:string, has_cap:bool, retired:bool}|null $approver 承認者の情報。ユーザーが存在しなければ null
     */
    public static function problem(string $kind, ?array $approver): ?string
    {
        $label = $kind === self::FINAL ? '最終承認者' : '確認者';
        $need  = $kind === self::FINAL ? '人事管理担当者' : '承認者';
        if ($approver === null) {
            return $label . 'に設定された社員が見つかりません。設定し直してください。';
        }
        if ($approver['retired']) {
            return sprintf('%sの%sさんは退職しているため、承認できません。別の%sを設定してください。', $label, $approver['name'], $label);
        }
        if (!$approver['has_cap']) {
            return sprintf(
                '%sの%sさんは、権限グループが「%s」以上ではないため、このままでは承認できません。%sさんの編集画面で、権限グループを「%s」以上に変えてください。',
                $label,
                $approver['name'],
                $need,
                $approver['name'],
                $need
            );
        }
        return null;
    }
}
