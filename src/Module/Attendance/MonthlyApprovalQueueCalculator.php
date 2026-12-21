<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 月次勤怠の承認待ちの件数（5x-3。00 §3.2.4・§3.3、03 §3.4）。純粋関数。
 *
 * 数えるもの（自分の月は数えない。自分の月は承認できないため）：
 * ・確認者（承認者以上）… 自分が確認者になっている社員の「提出済み」。
 * ・人事管理担当者以上 … 「チェック済み」（最終承認待ち）と、
 *   確認者が未設定か承認できない社員の「提出済み」（人事管理担当者がチェック承認するしかないため）。
 */
final class MonthlyApprovalQueueCalculator
{
    /**
     * @param array<int, array{user_id:int, status:string, first_id:int, first_ok:bool}> $rows
     *        月次の行。first_id は対象社員の確認者、first_ok はその確認者が承認できるか
     */
    public static function pending_count(array $rows, int $actor_id, bool $is_approver, bool $can_final): int
    {
        $n = 0;
        foreach ($rows as $r) {
            if ((int) $r['user_id'] === $actor_id) {
                continue;
            }
            if ($r['status'] === MonthlySummaryCalculator::SUBMITTED) {
                $mine  = $is_approver && (int) $r['first_id'] === $actor_id;
                $no_checker = !($r['first_id'] > 0 && $r['first_ok']);
                if ($mine || ($can_final && $no_checker)) {
                    $n++;
                }
            } elseif ($r['status'] === MonthlySummaryCalculator::CHECKED && $can_final) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * 「月次勤怠の承認」タイルのバッジ。0件なら null。
     *
     * @return array{text:string, tone:string}|null
     */
    public static function tile_badge(int $count): ?array
    {
        return $count > 0 ? ['text' => '承認待ち ' . $count, 'tone' => 'warning'] : null;
    }
}
