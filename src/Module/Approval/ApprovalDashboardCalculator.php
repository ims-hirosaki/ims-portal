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
}
