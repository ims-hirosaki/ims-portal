<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\BusinessRepository;
use IMS\Module\Attendance\MonthlySummaryService;
use IMS\Module\Attendance\SalaryCycleSettings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * スタッフによる通勤レコードの編集（事業の選択・往復/片道の変更）と、事業の自動設定。
 *
 * ・編集できるのは本人の通勤レコードだけ。提出済み以降の月度は編集できない（§3.5。確定後は完全ロック）。
 * ・変更・分割・統合は、自動生成（CommuteService）と重ならないよう、社員×日付ごとに1つずつ行う（CommuteDayLock。5ab-2）。
 * ・事業の自動設定は、その日の事業別時間が1事業だけで、まだ事業が未設定のときに限る（§3.1）。
 */
final class CommuteEditService
{
    /**
     * @return array<string, mixed>|\WP_Error 成功時は更新後のレコード
     */
    public static function update(int $user_id, int $expense_id, ?int $business_id, ?string $commute_type)
    {
        return self::with_day_lock($user_id, $expense_id, static fn () => self::update_locked($user_id, $expense_id, $business_id, $commute_type));
    }

    /** @return array<string, mixed>|\WP_Error */
    private static function update_locked(int $user_id, int $expense_id, ?int $business_id, ?string $commute_type)
    {
        $record = ExpenseRepository::find_by_id($expense_id, $user_id);
        if ($record === null || $record['expense_type'] !== 'commute') {
            return new \WP_Error('not_found', '対象の交通費が見つかりません。');
        }

        $year_month = SalaryCycleSettings::year_month_for_date((string) $record['work_date']);
        if (!MonthlySummaryService::is_editable($user_id, $year_month)) {
            return new \WP_Error('month_locked', 'この月度はすでに提出されているため、編集できません。');
        }

        $result = CommuteEditCalculator::build_update($record, $business_id, $commute_type, self::active_business_ids(), CalcSettings::rounding_mode());
        if (isset($result['error'])) {
            return new \WP_Error($result['error'][0], $result['error'][1]);
        }

        if (!ExpenseRepository::update($expense_id, $user_id, $result['update'])) {
            return new \WP_Error('db_error', '保存に失敗しました。');
        }
        return ExpenseRepository::find_by_id($expense_id, $user_id) ?? $record;
    }

    /**
     * 通勤を往路・復路の2件に分ける（04 §3.3②。「出勤時は事業A・退勤時は事業B」に対応）。
     *
     * ・分けられるのは、往復で、0円処理でない、まだ分けていない通勤だけ。
     * ・各件は片道（one_way）で、往路は元の行、復路は同じ内容の新しい行。事業は元の事業を両方に引き継ぐ（片方だけ変えればよい）。
     * ・各件の金額は、往復距離の半分を丸めて計算する（往路・復路で同じ距離）。
     * ・元の行の更新と復路の追加は1つのトランザクション。失敗したら何も変えない。
     *
     * @return true|\WP_Error
     */
    public static function split(int $user_id, int $expense_id)
    {
        return self::with_day_lock($user_id, $expense_id, static fn () => self::split_locked($user_id, $expense_id));
    }

    /** @return true|\WP_Error */
    private static function split_locked(int $user_id, int $expense_id)
    {
        global $wpdb;

        $record = ExpenseRepository::find_by_id($expense_id, $user_id);
        if ($record === null || $record['expense_type'] !== 'commute') {
            return new \WP_Error('not_found', '対象の交通費が見つかりません。');
        }
        $locked = self::lock_error($user_id, (string) $record['work_date']);
        if ($locked !== null) {
            return $locked;
        }
        if (($record['commute_leg'] ?? null) !== null) {
            return new \WP_Error('validation', 'この日はすでに往路・復路に分けています。');
        }
        if ($record['commute_type'] !== 'round_trip') {
            return new \WP_Error('validation', '往復の通勤だけ、往路・復路に分けられます。');
        }
        if ((int) $record['is_zero_suppressed'] === 1) {
            return new \WP_Error('validation', '有給・振替休・在宅の日（0円）は、往路・復路に分けられません。');
        }

        $amount = ExpenseCalculator::commute_amount((float) $record['distance_km'], 'one_way', (float) $record['unit_price'], CalcSettings::rounding_mode());
        $inbound = [
            'user_id'            => $user_id,
            'work_date'          => $record['work_date'],
            'expense_type'       => 'commute',
            'commute_type'       => 'one_way',
            'commute_leg'        => 'inbound',
            'is_round_trip'      => 0,
            'business_id'        => $record['business_id'] !== null ? (int) $record['business_id'] : null,
            'distance_km'        => $record['distance_km'],
            'unit_price'         => $record['unit_price'],
            'amount'             => $amount,
            'is_auto_generated'  => 1,
            'is_zero_suppressed' => 0,
        ];

        $wpdb->query('START TRANSACTION');
        $ok = ExpenseRepository::update($expense_id, $user_id, ['commute_type' => 'one_way', 'commute_leg' => 'outbound', 'amount' => $amount])
            && ExpenseRepository::insert($inbound);
        if (!$ok) {
            $wpdb->query('ROLLBACK');
            return new \WP_Error('db_error', '保存に失敗しました。何も変更していません。');
        }
        $wpdb->query('COMMIT');
        return true;
    }

    /**
     * 往路・復路の分割をやめて、1件の往復に戻す。事業は往路の事業にそろえる（復路の行は削除する）。
     * 往路の更新と復路の削除は1つのトランザクション。
     *
     * @return true|\WP_Error
     */
    public static function merge(int $user_id, int $expense_id)
    {
        return self::with_day_lock($user_id, $expense_id, static fn () => self::merge_locked($user_id, $expense_id));
    }

    /** @return true|\WP_Error */
    private static function merge_locked(int $user_id, int $expense_id)
    {
        global $wpdb;

        $record = ExpenseRepository::find_by_id($expense_id, $user_id);
        if ($record === null || $record['expense_type'] !== 'commute') {
            return new \WP_Error('not_found', '対象の交通費が見つかりません。');
        }
        $locked = self::lock_error($user_id, (string) $record['work_date']);
        if ($locked !== null) {
            return $locked;
        }

        $outbound = null;
        $inbound  = null;
        foreach (ExpenseRepository::commutes_for_date($user_id, (string) $record['work_date']) as $r) {
            if ($r['commute_leg'] === 'outbound') {
                $outbound = $r;
            } elseif ($r['commute_leg'] === 'inbound') {
                $inbound = $r;
            }
        }
        if ($outbound === null || $inbound === null) {
            return new \WP_Error('validation', 'この日は往路・復路に分けていません。');
        }

        $amount = (int) $outbound['is_zero_suppressed'] === 1
            ? 0
            : ExpenseCalculator::commute_amount((float) $outbound['distance_km'], 'round_trip', (float) $outbound['unit_price'], CalcSettings::rounding_mode());

        $wpdb->query('START TRANSACTION');
        $ok = ExpenseRepository::update((int) $outbound['id'], $user_id, ['commute_type' => 'round_trip', 'commute_leg' => null, 'amount' => $amount])
            && ExpenseRepository::delete_commute_by_id((int) $inbound['id'], $user_id);
        if (!$ok) {
            $wpdb->query('ROLLBACK');
            return new \WP_Error('db_error', '保存に失敗しました。何も変更していません。');
        }
        $wpdb->query('COMMIT');
        return true;
    }

    /**
     * 対象の通勤レコードの日の排他を取って $fn を実行する。$fn はレコードを読み直してから判断する。
     *
     * @return mixed|\WP_Error
     */
    private static function with_day_lock(int $user_id, int $expense_id, callable $fn)
    {
        $record = ExpenseRepository::find_by_id($expense_id, $user_id);
        if ($record === null) {
            return new \WP_Error('not_found', '対象の交通費が見つかりません。');
        }
        return CommuteDayLock::run($user_id, (string) $record['work_date'], $fn, null)
            ?? new \WP_Error('busy', 'ほかの処理と重なったため、保存できませんでした。少し待ってから、もう一度お試しください。');
    }

    /** 提出済み以降の月度なら編集できないエラーを返す（編集できるなら null）。 */
    private static function lock_error(int $user_id, string $work_date): ?\WP_Error
    {
        if (!MonthlySummaryService::is_editable($user_id, SalaryCycleSettings::year_month_for_date($work_date))) {
            return new \WP_Error('month_locked', 'この月度はすでに提出されているため、編集できません。');
        }
        return null;
    }

    /**
     * 期間内で事業が未設定の通勤レコードに、事業別時間から事業を設定する。
     * 1事業だけの日はその事業、複数事業で時間が最多の事業が1つに決まる日はその事業（4ac。ユーザー確認済み）。
     * 最多が並ぶ日・事業別時間の無い日は未設定のまま（スタッフが選ぶ）。設定済みの事業は変えない。
     * 提出済み以降の月度には何もしない。ベストエフォート（失敗しても画面表示は続ける）。
     */
    public static function auto_assign_business(int $user_id, string $year_month, string $start, string $end): void
    {
        if (!MonthlySummaryService::is_editable($user_id, $year_month)) {
            return;
        }
        try {
            $active = self::active_business_ids();
            $by_day = ExpenseRepository::project_minutes_by_date($user_id, $start, $end);
            foreach (ExpenseRepository::commutes_in_range($user_id, $start, $end) as $rec) {
                $date = (string) $rec['work_date'];
                if ($rec['business_id'] !== null) {
                    continue;
                }
                $s = BusinessSuggester::suggest($by_day[$date] ?? []);
                if (in_array($s['basis'], [BusinessSuggester::SINGLE, BusinessSuggester::TOP], true) && isset($active[$s['business_id']])) {
                    ExpenseRepository::update((int) $rec['id'], $user_id, ['business_id' => $s['business_id']]);
                }
            }
        } catch (\Throwable $e) {
            // ベストエフォート
        }
    }

    /** @return array<int, bool> 選べる（有効な）事業のID => true */
    public static function active_business_ids(): array
    {
        $ids = [];
        foreach (BusinessRepository::all(false) as $b) {
            $ids[(int) $b['business_id']] = true;
        }
        return $ids;
    }
}
