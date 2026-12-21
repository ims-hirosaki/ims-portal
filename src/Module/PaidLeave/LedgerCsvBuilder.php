<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 有給の CSV（09 §5.5）。全員の一覧と、社員ごとの管理簿（付与と取得）。純粋関数。
 *
 * 文字コードは UTF-8（BOM 付き）・改行は CRLF（Excel で開けるように。社員CSVと同じ）。
 */
final class LedgerCsvBuilder
{
    public const SUMMARY_HEADER = [
        '社員番号', '氏名', '所属', '在籍状況', '入社日', '前回の付与日', '前回の付与日数', '残日数',
        'いちばん近い有効期限', 'その日に消える分', '年5日の期限', '年5日の取らせる日数', '年5日の取った日数', '年5日の足りない日数', '年5日の状態',
    ];

    public const LEDGER_HEADER = ['社員番号', '氏名', '記録', '日付', '内容', '日数', '有効期限', '備考'];

    /**
     * 全員の一覧の行（見出しを含む）。
     *
     * @param array<int, array{code:string, name:string, org:string, employment_status:string, status:array<string,mixed>}> $entries
     * @return array<int, array<int, string>>
     */
    public static function summary_rows(array $entries): array
    {
        $rows = [self::SUMMARY_HEADER];
        foreach ($entries as $e) {
            $s    = $e['status'];
            $b    = $s['balance'];
            $last = $s['last_grant'];
            $five = $s['five']['current'] ?? null;
            $next = $b['next_expiry'];
            $rows[] = [
                $e['code'],
                $e['name'],
                $e['org'],
                $e['employment_status'],
                (string) ($s['terms']['hire_date'] ?? ''),
                $last ? (string) $last['grant_date'] : '',
                $last ? EmployeeLeaveStatus::amount_label((float) $last['granted_days'], (int) $last['granted_hours']) : '',
                BalanceCalculator::label((int) $b['remaining'], (int) $s['day_hours']),
                $next ? (string) $next['date'] : '',
                $next ? BalanceCalculator::label((int) $next['units'], (int) $s['day_hours']) : '',
                $five ? (string) $five['end'] : '',
                $five ? EmployeeLeaveStatus::days_label((float) $five['required']) : '',
                $five ? EmployeeLeaveStatus::days_label((float) $five['taken']) : '',
                $five ? EmployeeLeaveStatus::days_label((float) $five['shortfall']) : '',
                self::five_state_label((string) $s['five_state']),
            ];
        }
        return $rows;
    }

    /**
     * 社員ごとの管理簿の行（見出しを含む）。付与と取得を日付の順に並べる。取り消した付与は備考に書いて残す。
     * 今日より後の取得（決裁済みの先の予定）は備考に「予定」と書く。
     *
     * @param array<int, array{code:string, name:string, status:array<string,mixed>}> $entries
     * @param string $today 今日（'' なら予定の印を付けない）
     * @return array<int, array<int, string>>
     */
    public static function ledger_rows(array $entries, string $today = ''): array
    {
        $rows = [self::LEDGER_HEADER];
        foreach ($entries as $e) {
            $s     = $e['status'];
            $lines = [];
            foreach ((array) $s['grants'] as $g) {
                $note = (string) ($g['note'] ?? '');
                if (!empty($g['voided_at'])) {
                    $note = trim('取り消し（' . substr((string) $g['voided_at'], 0, 10) . '）' . (string) ($g['void_reason'] ?? '') . ' ' . $note);
                }
                $lines[] = [(string) $g['grant_date'], 0, [
                    $e['code'], $e['name'], '付与', (string) $g['grant_date'], EmployeeLeaveStatus::grant_type_label((string) $g['grant_type']),
                    EmployeeLeaveStatus::amount_label((float) $g['granted_days'], (int) $g['granted_hours']), (string) $g['expires_on'], $note,
                ]];
            }
            foreach ((array) $s['usages'] as $u) {
                $lines[] = [(string) $u['date'], 1, [
                    $e['code'], $e['name'], '取得', (string) $u['date'], EmployeeLeaveStatus::usage_label($u),
                    match ((string) $u['kind']) { LeaveUsage::FULL => '1', LeaveUsage::HALF => '0.5', default => '' }, '',
                    implode('　', array_filter([
                        !empty($u['approval_id']) ? '申請番号 ' . (int) $u['approval_id'] : '',
                        $today !== '' && (string) $u['date'] > $today ? '予定（まだ先の日）' : '',
                    ])),
                ]];
            }
            usort($lines, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            foreach ($lines as $l) {
                $rows[] = $l[2];
            }
        }
        return $rows;
    }

    public static function five_state_label(string $state): string
    {
        return match ($state) {
            EmployeeLeaveStatus::FIVE_NOTICE  => 'お知らせ中（まだ届いていない）',
            EmployeeLeaveStatus::FIVE_OVERDUE => '期限を過ぎて届かなかった',
            default                           => '',
        };
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    public static function to_csv(array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            return '';
        }
        foreach ($rows as $row) {
            fputcsv($fh, $row, ',', '"', '');
        }
        rewind($fh);
        $body = (string) stream_get_contents($fh);
        fclose($fh);
        return "\xEF\xBB\xBF" . (string) preg_replace('/(?<!\r)\n/', "\r\n", $body);
    }
}
