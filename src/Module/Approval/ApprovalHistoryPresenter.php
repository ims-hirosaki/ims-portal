<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 申請履歴（05 §5.1.2）の表示内容を決める。純粋関数（DB/WPに触れない）。
 *
 * ・一覧の要約（対象日・区分など1行）
 * ・入力内容の表示（選択肢は名前に、金額は「円」付きに、事業は事業名に）
 * ・承認ルートの進み具合（済み・いまの人・これから・差し戻し・却下・本人のため省略）
 * ・承認ログの表示名（2回目以降の提出は「再提出」）
 */
final class ApprovalHistoryPresenter
{
    // 承認ルートの各ステップの状態
    public const STEP_DONE      = 'done';
    public const STEP_CURRENT   = 'current';
    public const STEP_WAITING   = 'waiting';
    public const STEP_RETURNED  = 'returned';
    public const STEP_DISMISSED = 'dismissed';
    public const STEP_SKIPPED   = 'skipped';

    public const LOG_LABELS = [
        'submitted'      => '提出',
        'step_approved'  => '承認',
        'final_approved' => '最終承認（決裁完了）',
        'rejected'       => '差し戻し',
        'dismissed'      => '却下',
        'withdrawn'      => '取り下げ',
        'cancelled'      => '管理者取消',
    ];

    /** 「申請履歴」タブの件数バッジ（§5.1：審査中と差し戻しの合計）。 */
    public static function badge_count(array $rows): int
    {
        return count(array_filter($rows, static fn(array $r): bool => in_array((string) $r['status'], [ApprovalStateMachine::PENDING, ApprovalStateMachine::REJECTED], true)));
    }

    /**
     * 一覧に出す1行の要約。
     *
     * @param array<string, string> $in 入力項目
     * @param string $this_year 今年（'2026'）。今年の日付は年を省く
     */
    public static function summary(?string $form_key, array $in, string $this_year): string
    {
        $d = static fn(string $k): string => self::date($in[$k] ?? '', $this_year);
        $range = static function (string $a, string $b) use ($d, $in): string {
            $from = $d($a);
            $to   = $d($b);
            return ($in[$b] ?? '') === '' || ($in[$a] ?? '') === ($in[$b] ?? '') ? $from : "{$from}〜{$to}";
        };

        switch ($form_key) {
            case ApprovalTypeCatalog::PAID_LEAVE:
                $type = ApprovalFormDefinition::LEAVE_TYPES[$in['leave_type'] ?? ''] ?? '';
                if (($in['leave_type'] ?? '') === 'hourly') {
                    return self::join([$d('leave_start_date'), self::time_range($in['leave_time_start'] ?? '', $in['leave_time_end'] ?? '')]) . ($type !== '' ? "（{$type}）" : '');
                }
                return $range('leave_start_date', 'leave_end_date') . ($type !== '' ? "（{$type}）" : '');
            case ApprovalTypeCatalog::LATE_EARLY:
                $type = ApprovalFormDefinition::LATE_EARLY_TYPES[$in['late_early_type'] ?? ''] ?? '';
                return self::join([$d('target_date'), $type]) . (($in['expected_time'] ?? '') !== '' ? '（' . $in['expected_time'] . '）' : '');
            case ApprovalTypeCatalog::OVERTIME:
                return self::join([$d('target_date'), self::time_range($in['overtime_start_time'] ?? '', $in['overtime_end_time'] ?? '')]);
            case ApprovalTypeCatalog::BUSINESS_TRIP:
                return self::join([$range('trip_start_date', 'trip_end_date'), $in['destination'] ?? '']);
            case ApprovalTypeCatalog::EXPENSE:
                return self::join([$d('expense_date'), (string) ($in['payee'] ?? ''), self::yen($in['amount'] ?? '')]);
            case ApprovalTypeCatalog::TRIP_ALLOWANCE:
                return self::join([$range('period_start', 'period_end'), self::yen($in['allowance_amount'] ?? '')]);
            default:
                $content = preg_replace('/\s+/u', ' ', (string) ($in['content'] ?? '')) ?? '';
                if (mb_strlen($content) > 30) {
                    $content = mb_substr($content, 0, 30) . '…';
                }
                return self::join([$d('target_date'), self::yen($in['amount'] ?? ''), $content]);
        }
    }

    /**
     * 入力内容を「項目名・値」の並びにする（未入力の項目は出さない）。
     *
     * @param array<string, string> $in
     * @param array<int, string> $business_names 事業ID => 事業名
     * @return array<int, array{label:string, value:string, receipt?:bool}> receipt は領収書の行（5m-1）
     */
    public static function fields(?string $form_key, array $in, array $business_names, string $this_year): array
    {
        $defs = $form_key !== null ? (ApprovalFormDefinition::definitions()[$form_key] ?? []) : [];
        $out = [];
        foreach ($defs as $name => $def) {
            $v = (string) ($in[$name] ?? '');
            if ($v === '') {
                continue;
            }
            switch ($def['type']) {
                case 'choice':
                    $v = $def['choices'][$v] ?? $v;
                    break;
                case 'date':
                    $v = self::date($v, $this_year);
                    break;
                case 'amount':
                    $v = self::yen($v);
                    break;
                case 'business':
                    $v = $business_names[(int) $v] ?? "（削除された事業 No.{$v}）";
                    break;
                case 'trip':
                    $v = "出張申請 No.{$v}";
                    break;
                case 'receipt': // token ではなく元のファイル名を出す。リンクは画面側（ApprovalViewParts::fields）で付ける
                    $out[] = ['label' => self::plain_label($def['label']), 'value' => ($in['receipt_name'] ?? '') !== '' ? (string) $in['receipt_name'] : '領収書', 'receipt' => true];
                    continue 2;
            }
            $out[] = ['label' => self::plain_label($def['label']), 'value' => $v];
            if ($name === 'leave_time_end' && ($in['leave_hours'] ?? '') !== '') {
                $out[] = ['label' => '取得時間', 'value' => $in['leave_hours'] . '時間'];
            }
        }
        if ($defs === []) {
            foreach ($in as $k => $v) { // フォームの定義が無い種類（経費精算など）は、そのまま並べる
                if ($v !== '') {
                    $out[] = ['label' => $k, 'value' => $v];
                }
            }
        }
        return $out;
    }

    /**
     * 承認ルートの進み具合。current_step は飛ばしたステップを数えない（ApprovalRouteResolver と同じ）。
     *
     * @param array<int, array{order:int, type:string, approver_id:int, skipped:bool}> $steps '_route_snapshot'
     * @return array<int, array{order:int, type:string, approver_id:int, state:string}>
     */
    public static function route_progress(array $steps, string $status, int $current_step): array
    {
        $out = [];
        $n = 0;
        foreach ($steps as $s) {
            if (!empty($s['skipped'])) {
                $state = self::STEP_SKIPPED;
            } else {
                $n++;
                $state = self::step_state($n, $status, $current_step);
            }
            $out[] = ['order' => (int) $s['order'], 'type' => (string) $s['type'], 'approver_id' => (int) $s['approver_id'], 'state' => $state];
        }
        return $out;
    }

    /**
     * ログに表示名を付ける。2回目以降の「提出」は「再提出」。
     *
     * @param array<int, array{action:string}> $logs 古い順
     * @return array<int, array<string, mixed>> 各行に label を足したもの
     */
    public static function log_entries(array $logs): array
    {
        $submitted = 0;
        $out = [];
        foreach ($logs as $log) {
            $label = self::LOG_LABELS[$log['action']] ?? $log['action'];
            if ($log['action'] === 'submitted' && $submitted++ > 0) {
                $label = '再提出';
            }
            $out[] = $log + ['label' => $label];
        }
        return $out;
    }

    /**
     * 承認ログに、システムの記録（退勤打刻とのずれのアラート。5n-2）を時刻順に混ぜる。同じ時刻なら承認ログが先。
     *
     * @param array<int, array<string, mixed>> $entries log_entries() の結果
     * @param array<int, array<string, mixed>> $system  OvertimeDivergenceCalculator::alert_log_entries() の結果
     */
    public static function with_system_entries(array $entries, array $system): array
    {
        if ($system === []) {
            return $entries;
        }
        $all = array_merge($entries, $system);
        usort($all, static fn(array $a, array $b): int => strcmp((string) $a['acted_at'], (string) $b['acted_at']));
        return $all;
    }

    /**
     * 差し戻し・却下の申請で強調して出す、いちばん新しい差し戻し・却下の記録。それ以外のステータスでは null。
     *
     * @param array<int, array{action:string}> $logs 古い順
     */
    public static function last_decision(array $logs, string $status): ?array
    {
        $action = [ApprovalStateMachine::REJECTED => 'rejected', ApprovalStateMachine::DISMISSED => 'dismissed'][$status] ?? null;
        if ($action === null) {
            return null;
        }
        foreach (array_reverse($logs) as $log) {
            if ($log['action'] === $action) {
                return $log;
            }
        }
        return null;
    }

    /** 'YYYY-MM-DD' → 「12月24日」（今年以外は「2027年1月5日」）。形が違えばそのまま。 */
    public static function date(string $ymd, string $this_year): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m)) {
            return $ymd;
        }
        $md = (int) $m[2] . '月' . (int) $m[3] . '日';
        return $m[1] === $this_year ? $md : "{$m[1]}年{$md}";
    }

    /** 終了が開始より前なら日をまたぐ（残業）。 */
    private static function time_range(string $start, string $end): string
    {
        if ($start === '' && $end === '') {
            return '';
        }
        $overnight = $start !== '' && $end !== '' && $end < $start;
        return $start . '〜' . ($overnight ? '翌' : '') . $end;
    }

    private static function yen(string $v): string
    {
        return $v !== '' && ctype_digit($v) ? number_format((int) $v) . '円' : $v;
    }

    /** 入力欄のラベルから「（任意）」などの入力用の注記を外す。 */
    private static function plain_label(string $label): string
    {
        return (string) preg_replace(['/（任意）$/u', '/・任意）$/u'], ['', '）'], $label);
    }

    /** @param string[] $parts */
    private static function join(array $parts): string
    {
        return implode(' ', array_filter($parts, static fn(string $p): bool => $p !== ''));
    }

    private static function step_state(int $n, string $status, int $current): string
    {
        switch ($status) {
            case ApprovalStateMachine::CONFIRMED:
            case ApprovalStateMachine::CANCELLED:
                return self::STEP_DONE;
            case ApprovalStateMachine::PENDING:
                return $n < $current ? self::STEP_DONE : ($n === $current ? self::STEP_CURRENT : self::STEP_WAITING);
            case ApprovalStateMachine::REJECTED:
                return $n < $current ? self::STEP_DONE : ($n === $current ? self::STEP_RETURNED : self::STEP_WAITING);
            case ApprovalStateMachine::DISMISSED:
                return $n < $current ? self::STEP_DONE : ($n === $current ? self::STEP_DISMISSED : self::STEP_WAITING);
            default: // 取り下げ・下書き
                return $n < $current ? self::STEP_DONE : self::STEP_WAITING;
        }
    }
}
