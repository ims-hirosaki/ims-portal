<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

use IMS\Module\Attendance\AttendanceFlagCalculator;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 稟議管理画面（社員管理 > 稟議管理。05 §5.3。Phase 5l-1）の表示データ。DB/WPに触れない純粋関数。
 */
final class ApprovalAdminPresenter
{
    public const PER_PAGE = 50;

    /**
     * 画面のフィルタ（GET）を整える。知らない値は「指定なし」にする。
     *
     * @param array<string, mixed> $get
     * @param int[]                $type_ids 選べる申請の種類
     * @return array{type_id:int, status:string, user_id:int, from:string, to:string, page:int}
     */
    public static function filters(array $get, array $type_ids): array
    {
        $type_id = (int) ($get['type_id'] ?? 0);
        $status  = is_string($get['status'] ?? null) ? $get['status'] : '';
        $from    = self::date(is_string($get['from'] ?? null) ? $get['from'] : '');
        $to      = self::date(is_string($get['to'] ?? null) ? $get['to'] : '');
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        return [
            'type_id' => in_array($type_id, $type_ids, true) ? $type_id : 0,
            'status'  => in_array($status, self::statuses(), true) ? $status : '',
            'user_id' => max(0, (int) ($get['user_id'] ?? 0)),
            'from'    => $from,
            'to'      => $to,
            'page'    => max(1, (int) ($get['paged'] ?? 1)),
        ];
    }

    /** @return array<int, string> フィルタで選べるステータス（下書きは出さない） */
    public static function statuses(): array
    {
        return array_values(array_diff(ApprovalStateMachine::STATUSES, [ApprovalStateMachine::DRAFT]));
    }

    /** @return array{from:string, to:string} 今日を含む月の [1日 0:00, 翌月1日 0:00) */
    public static function month_range(string $today): array
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $today) ?: new \DateTimeImmutable('today');
        $first = $d->modify('first day of this month');
        return ['from' => $first->format('Y-m-d 00:00:00'), 'to' => $first->modify('+1 month')->format('Y-m-d 00:00:00')];
    }

    public static function total_pages(int $total): int
    {
        return max(1, (int) ceil($total / self::PER_PAGE));
    }

    /** 一覧の「連携」列。勤怠に反映したものに印を付ける。 */
    public static function linkage_label(bool $has_snapshot, string $status, string $type_code = ''): string
    {
        if (!$has_snapshot) {
            return '';
        }
        if (ExpenseClaimCalculator::is_target($type_code)) { // 5m-2：経費精算・出張手当
            return match ($status) {
                ApprovalStateMachine::CONFIRMED => '経費に記録済み',
                ApprovalStateMachine::CANCELLED => '経費の記録を取消済み',
                default                         => '',
            };
        }
        return match ($status) {
            ApprovalStateMachine::CONFIRMED => '勤怠に反映済み',
            ApprovalStateMachine::CANCELLED => '勤怠を元に戻し済み',
            default                         => '',
        };
    }

    /** 詳細画面の見出し（勤怠に反映する種類か、経費に記録する種類か）。 */
    public static function linkage_heading(string $type_code): string
    {
        return ExpenseClaimCalculator::is_target($type_code) ? '経費への記録' : '勤怠への反映';
    }

    /** 取消のときに「勤怠の提出状況・書き換え」で止まることがある種類か（取消フォームの注意書きに使う）。 */
    public static function cancel_checks_attendance(?string $json): bool
    {
        $s = is_string($json) ? json_decode($json, true) : null;
        return is_array($s) && in_array((string) ($s['type'] ?? ''), [ApprovalTypeCatalog::PAID_LEAVE, ApprovalTypeCatalog::OVERTIME, ApprovalTypeCatalog::LATE_EARLY], true);
    }

    /**
     * 決裁完了の連動で勤怠をどう書き換えたか（'_rollback_snapshot' の中身を平易な文にする）。読めなければ空配列。
     *
     * @return array<int, string>
     */
    public static function snapshot_lines(?string $json): array
    {
        $s = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($s)) {
            return [];
        }
        $type = (string) ($s['type'] ?? '');
        if ($type === 'expense_claim') { // 5m-2
            $what = ($s['claim_type'] ?? '') === 'trip_allowance' ? '出張手当' : '経費';
            return [PaidLeaveCheck::month_label((string) ($s['target_year_month'] ?? '')) . 'の事業別の' . $what . 'として '
                . number_format((int) ($s['amount'] ?? 0)) . '円を記録しました'];
        }
        if ($type === ApprovalTypeCatalog::PAID_LEAVE) {
            $applied = AttendanceFlagCalculator::label((string) ($s['applied_flag'] ?? ''));
            if (($s['applied_minutes'] ?? null) !== null) {
                $applied .= '（' . self::minutes_label((int) $s['applied_minutes']) . '）';
            }
            $lines = [];
            foreach ((array) ($s['days'] ?? []) as $day) {
                $before = AttendanceFlagCalculator::label((string) ($day['flag'] ?? AttendanceFlagCalculator::NONE));
                $lines[] = PaidLeaveCheck::date_label((string) ($day['date'] ?? '')) . '：勤怠を「' . $applied . '」にしました（前は「' . $before . '」）';
            }
            return $lines;
        }
        $date = PaidLeaveCheck::date_label((string) ($s['date'] ?? ''));
        if ($type === ApprovalTypeCatalog::OVERTIME) {
            return [$date . '：残業の承認を記録しました（' . self::minutes_label((int) ($s['added_minutes'] ?? 0)) . '。この日の合計 '
                . self::minutes_label((int) ($s['applied']['overtime_approved_minutes'] ?? 0)) . '）'];
        }
        if ($type === ApprovalTypeCatalog::LATE_EARLY) {
            $note  = (string) ($s['applied']['note'] ?? '');
            $lines = preg_split('/\R/u', $note) ?: [];
            return [$date . '：勤怠のメモに「' . (string) end($lines) . '」を書きました'];
        }
        return [];
    }

    /**
     * 管理者取消で元に戻す内容（取消の前に見せる。§5.3。5l-2）。勤怠に反映していなければ空配列。
     *
     * @return array<int, string>
     */
    public static function cancel_effects(?string $json): array
    {
        $s    = is_string($json) ? json_decode($json, true) : null;
        $type = is_array($s) ? (string) ($s['type'] ?? '') : '';
        return match ($type) {
            ApprovalTypeCatalog::PAID_LEAVE => [
                '勤怠のフラグを、決裁の前の状態に戻します',
                '有給の日に自動で割り当てた事業別時間を消します',
                '有給で0円にした通勤の交通費を、元の金額に計算し直します',
            ],
            ApprovalTypeCatalog::OVERTIME   => ['勤怠の残業の承認の記録から、この申請の時間を引きます'],
            ApprovalTypeCatalog::LATE_EARLY => ['勤怠のメモから、この申請の行を消します'],
            'expense_claim'                 => ['事業別の経費の記録を「取消」にします（記録そのものは消さずに残します）'],
            default                         => [],
        };
    }

    /** 90 → '1時間30分'、120 → '2時間'、45 → '45分'。 */
    public static function minutes_label(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        if ($h === 0) {
            return $m . '分';
        }
        return $h . '時間' . ($m > 0 ? $m . '分' : '');
    }

    private static function date(string $v): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return ($d !== false && $d->format('Y-m-d') === $v) ? $v : '';
    }

    /**
     * 一覧の「連携」に出す打刻とのずれの印（§5.3「⚠ 打刻乖離」。5n）。決裁完了の残業申請で、ずれがしきい値以上のときだけ。
     *
     * @param array{divergent:bool}|null $c OvertimeDivergence::for_rows() の1件
     */
    public static function divergence_label(?array $c, string $status): string
    {
        return $status === ApprovalStateMachine::CONFIRMED && !empty($c['divergent']) ? '⚠ 打刻とずれあり' : '';
    }
}
