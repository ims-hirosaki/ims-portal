<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 提出時点の承認者の並びを決める（05_approval_workflow.md §2.2・§8.2）。純粋関数（DB/WPに触れない）。
 *
 * 決めごと（2026-12-17 ユーザー確認済み）：
 * ・承認者は**提出した時点で決めて固定する**。「直属チェック者」「最終管理者」は提出時の first_approver_id /
 *   final_approver_id を読んで実在のユーザーIDにし、wp_approval_meta の '_route_snapshot' に記録する
 *   （§2.2 は total_steps だけを固定と書くが、それだけでは途中で 01 の設定が変わると承認者が変わるため）。
 * ・ルートが1ステップも無い種別は**提出させない**（no_route）。
 * ・承認者が決まらないステップ（未設定・退職・存在しないユーザー）があれば**提出させない**（approver_missing）。
 * ・申請者本人が承認者になるステップは**飛ばす**（skipped。03 と同じく自己承認はさせない）。
 *   すべてのステップが本人なら**提出させない**（all_self）。
 *
 * 飛ばしたステップは記録に残す（承認ルートの表示で「本人のため省略」と出すため）が、current_step / total_steps は
 * 飛ばさなかったステップだけを 1 から数える。
 */
final class ApprovalRouteResolver
{
    public const SPECIFIC_USER  = 'specific_user';
    public const FIRST_APPROVER = 'first_approver';
    public const FINAL_APPROVER = 'final_approver';

    public const APPROVER_TYPES = [self::SPECIFIC_USER, self::FIRST_APPROVER, self::FINAL_APPROVER];

    private const SNAPSHOT_VERSION = 1;

    /**
     * @param array<int, array{step_order:int|string, approver_type:string, approver_user_id:int|string|null}> $route
     *        wp_approval_routes の行（その種別の分）。並び順は step_order で並べ直す。
     * @param callable(int):bool $is_available 承認者として使えるユーザーか（在籍していて存在する）
     * @return array{ok:true, steps:array<int, array{order:int, type:string, approver_id:int, skipped:bool}>, total_steps:int}
     *       | array{ok:false, code:string, message:string, step:?int}
     */
    public static function resolve(array $route, int $applicant_id, ?int $first_approver_id, ?int $final_approver_id, callable $is_available): array
    {
        if ($route === []) {
            return self::error('no_route', 'この申請の承認ルートがまだ設定されていないため、提出できません。人事に連絡してください。');
        }

        usort($route, static fn(array $a, array $b): int => (int) $a['step_order'] <=> (int) $b['step_order']);

        $steps = [];
        $n = 0;
        foreach ($route as $row) {
            $n++;
            $type = (string) $row['approver_type'];
            switch ($type) {
                case self::FIRST_APPROVER:
                    $approver = $first_approver_id;
                    break;
                case self::FINAL_APPROVER:
                    $approver = $final_approver_id;
                    break;
                case self::SPECIFIC_USER:
                    $approver = $row['approver_user_id'] !== null && $row['approver_user_id'] !== '' ? (int) $row['approver_user_id'] : null;
                    break;
                default:
                    return self::error('invalid_route', "承認ルートの {$n} 番目のステップの設定が正しくないため、提出できません。人事に連絡してください。", $n);
            }

            if ($approver === null || $approver <= 0 || !$is_available($approver)) {
                return self::error('approver_missing', self::missing_message($type, $n), $n);
            }

            $steps[] = ['order' => $n, 'type' => $type, 'approver_id' => $approver, 'skipped' => $approver === $applicant_id];
        }

        $total = count(array_filter($steps, static fn(array $s): bool => !$s['skipped']));
        if ($total === 0) {
            return self::error('all_self', '承認者がすべて申請者ご本人になるため、提出できません。人事に連絡してください。');
        }

        return ['ok' => true, 'steps' => $steps, 'total_steps' => $total];
    }

    /**
     * 飛ばさなかったステップの承認者IDを、承認の順に返す（添字0がステップ1）。
     *
     * @param array<int, array{approver_id:int, skipped:bool}> $steps
     * @return int[]
     */
    public static function approvers(array $steps): array
    {
        $ids = [];
        foreach ($steps as $s) {
            if (empty($s['skipped'])) {
                $ids[] = (int) $s['approver_id'];
            }
        }
        return $ids;
    }

    /**
     * current_step（1始まり。飛ばしたステップは数えない）の承認者ID。範囲外なら null。
     *
     * @param array<int, array{approver_id:int, skipped:bool}> $steps
     */
    public static function approver_at(array $steps, int $current_step): ?int
    {
        $ids = self::approvers($steps);
        return $ids[$current_step - 1] ?? null;
    }

    /**
     * '_route_snapshot' に保存する JSON。
     *
     * @param array<int, array{order:int, type:string, approver_id:int, skipped:bool}> $steps
     */
    public static function encode_snapshot(array $steps): string
    {
        return (string) json_encode(['version' => self::SNAPSHOT_VERSION, 'steps' => array_values($steps)], JSON_UNESCAPED_UNICODE);
    }

    /**
     * '_route_snapshot' を読み戻す。形が違えば null（呼び出し側で「承認者が分からない申請」として扱う）。
     *
     * @return array<int, array{order:int, type:string, approver_id:int, skipped:bool}>|null
     */
    public static function decode_snapshot(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['version'] ?? null) !== self::SNAPSHOT_VERSION || !is_array($data['steps'] ?? null)) {
            return null;
        }
        $steps = [];
        foreach ($data['steps'] as $s) {
            if (!is_array($s) || !isset($s['order'], $s['type'], $s['approver_id']) || !in_array($s['type'], self::APPROVER_TYPES, true)) {
                return null;
            }
            $steps[] = ['order' => (int) $s['order'], 'type' => (string) $s['type'], 'approver_id' => (int) $s['approver_id'], 'skipped' => !empty($s['skipped'])];
        }
        return $steps === [] ? null : $steps;
    }

    private static function missing_message(string $type, int $n): string
    {
        $who = [
            self::FIRST_APPROVER => '確認者（直属の上長）',
            self::FINAL_APPROVER => '最終管理者',
            self::SPECIFIC_USER  => '指名された承認者',
        ][$type];
        return "承認ルートの {$n} 番目の承認者（{$who}）が設定されていないか、在籍していないため、提出できません。人事に連絡してください。";
    }

    /** @return array{ok:false, code:string, message:string, step:?int} */
    private static function error(string $code, string $message, ?int $step = null): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'step' => $step];
    }
}
