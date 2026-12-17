<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ダッシュボード（/portal/）に出す稟議の件数とバッジ（00 §3.2.2・§3.2.4・§3.3・§5.3。5o-1）。純粋関数（DB/WPに触れない）。
 *
 * ・承認待ち（pending_approvals）：自分が現在のステップの承認者になっている審査中の申請の数。
 * ・差し戻し（returned_approvals）：自分の申請のうち差し戻しになっているものの数。
 * ・ヘッダーの🔔の数（badge_count）：上の2つの合計（§3.3「差し戻し通知」「承認待ち通知」）。
 */
final class ApprovalDashboardCalculator
{
    /** @return array{pending:int, returned:int} */
    public static function counts(int $assigned, int $rejected): array
    {
        return ['pending' => max(0, $assigned), 'returned' => max(0, $rejected)];
    }

    public static function badge_total(array $c): int
    {
        return $c['pending'] + $c['returned'];
    }

    /**
     * 「申請・承認」タイルのバッジ（§3.2.4「差し戻し件数バッジ」）。差し戻しがあれば朱、
     * 無くて承認待ちがあれば金。どちらも無ければ出さない。
     *
     * @param array{pending:int, returned:int} $c
     * @return array{text:string, tone:string}|null
     */
    public static function tile_badge(array $c): ?array
    {
        if ($c['returned'] > 0) {
            return ['text' => '差し戻し ' . $c['returned'], 'tone' => 'danger'];
        }
        if ($c['pending'] > 0) {
            return ['text' => '承認待ち ' . $c['pending'], 'tone' => 'warning'];
        }
        return null;
    }

    /**
     * 「申請・承認」ステータスカードの中身（§3.2.2）。
     *
     * @param array{pending:int, returned:int} $c
     * @param bool $is_approver 承認者のロールを持つか（持たない人には、承認待ちが0件なら承認待ちの行を出さない）
     * @return array{tone:string, lines:array<int, array{label:string, count:int, tone:string}>, empty:string}
     */
    public static function status_card(array $c, bool $is_approver): array
    {
        $lines = [];
        if ($is_approver || $c['pending'] > 0) {
            $lines[] = ['label' => 'あなたへの承認待ち', 'count' => $c['pending'], 'tone' => $c['pending'] > 0 ? 'warning' : 'neutral'];
        }
        $lines[] = ['label' => '差し戻された申請', 'count' => $c['returned'], 'tone' => $c['returned'] > 0 ? 'danger' : 'neutral'];
        return [
            'tone'  => $c['returned'] > 0 ? 'danger' : ($c['pending'] > 0 ? 'warning' : 'neutral'),
            'lines' => $lines,
            'empty' => self::badge_total($c) === 0 ? '対応が必要な申請はありません' : '',
        ];
    }

    /** 承認待ち一覧ウィジェットに出す最大件数（それより多いときは「ほか N 件」）。 */
    public const PENDING_LIST_MAX = 8;

    /**
     * 承認者向けの「承認待ち一覧」ウィジェットの中身（00 §3.2.3・§5.3 approver_widgets.pending_list。5o-2）。提出の古い順。
     *
     * @param array<int, array<string, mixed>> $assigned ApprovalReviewCalculator::assigned_to() の結果（提出の古い順）
     * @param callable(int):string $name     ユーザーID → 表示名
     * @param callable(int):string $url      申請ID → 決裁画面の URL
     * @return array{total:int, more:int, items:array<int, array{id:int, applicant:string, type_name:string, submitted:string, step:string, url:string}>}
     */
    public static function pending_list(array $assigned, callable $name, callable $url, string $this_year): array
    {
        $items = [];
        foreach (array_slice($assigned, 0, self::PENDING_LIST_MAX) as $r) {
            $id  = (int) $r['id'];
            $at  = (string) ($r['submitted_at'] ?? '');
            $items[] = [
                'id'        => $id,
                'applicant' => $name((int) $r['user_id']),
                'type_name' => (string) $r['type_name'],
                'submitted' => preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $at, $m) === 1
                    ? ($m[1] === $this_year ? '' : $m[1] . '年') . (int) $m[2] . '月' . (int) $m[3] . '日'
                    : '',
                'step'      => 'ステップ ' . (int) $r['current_step'] . '/' . (int) $r['total_steps'],
                'url'       => $url($id),
            ];
        }
        $total = count($assigned);
        return ['total' => $total, 'more' => max(0, $total - count($items)), 'items' => $items];
    }
}
