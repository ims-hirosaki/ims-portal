<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 承認ルート設定画面（05 §5.4・§2.2）から送られたステップの入力チェックと整形。純粋関数（DB/WPに触れない）。
 *
 * ・ステップは送られた順に 1 から番号を振り直す（画面で削除・並べ替えしても番号が飛ばない）。
 * ・「特定の人を指名」は、指名できる人（$is_selectable）の中から1人選ばれていること。
 *   確認者・最終管理者のステップは提出時に 01 の設定を読むので、ユーザーIDは保存しない。
 * ・ステップが0件でも保存できる（その種別は提出できなくなる。ApprovalRouteResolver の no_route）。
 * ・ステップ数の上限は MAX_STEPS（画面の誤操作で極端に長いルートを作らないため。要件定義書には上限の記載なし）。
 */
final class RouteEditCalculator
{
    public const MAX_STEPS = 10;

    /** 画面に出す承認者の種類の名前（§5.4 の文言） */
    public const TYPE_LABELS = [
        ApprovalRouteResolver::FIRST_APPROVER => '申請者の確認者（直属上長）',
        ApprovalRouteResolver::FINAL_APPROVER => '申請者の最終管理者',
        ApprovalRouteResolver::SPECIFIC_USER  => '特定の人を指名',
    ];

    /**
     * @param mixed $types   $_POST の approver_type[]（ステップ順）
     * @param mixed $users   $_POST の approver_user_id[]（同じ添字）
     * @param callable(int):bool $is_selectable 指名できる人か
     * @return array{ok:true, steps:array<int, array{step_order:int, approver_type:string, approver_user_id:?int}>}
     *       | array{ok:false, message:string}
     */
    public static function normalize($types, $users, callable $is_selectable): array
    {
        if ($types === null || $types === '') {
            $types = [];
        }
        if (!is_array($types) || ($users !== null && !is_array($users))) {
            return self::error('入力の形式が正しくありません。');
        }
        $users = is_array($users) ? $users : [];

        $types = array_values($types);
        $users_by_index = array_values($users);
        if (count($types) > self::MAX_STEPS) {
            return self::error('承認ステップは ' . self::MAX_STEPS . ' 個までです。');
        }

        $steps = [];
        foreach ($types as $i => $type) {
            $n = $i + 1;
            $type = is_string($type) ? $type : '';
            if (!in_array($type, ApprovalRouteResolver::APPROVER_TYPES, true)) {
                return self::error("{$n} 番目のステップの承認者の種類を選んでください。");
            }
            $user_id = null;
            if ($type === ApprovalRouteResolver::SPECIFIC_USER) {
                $raw = $users_by_index[$i] ?? '';
                $user_id = is_scalar($raw) && ctype_digit((string) $raw) ? (int) $raw : 0;
                if ($user_id <= 0) {
                    return self::error("{$n} 番目のステップで、指名する人を選んでください。");
                }
                if (!$is_selectable($user_id)) {
                    return self::error("{$n} 番目のステップで選んだ人は、承認者に指名できません（退職した人や、承認の権限が無い人は選べません）。");
                }
            }
            $steps[] = ['step_order' => $n, 'approver_type' => $type, 'approver_user_id' => $user_id];
        }

        return ['ok' => true, 'steps' => $steps];
    }

    /** @return array{ok:false, message:string} */
    private static function error(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
