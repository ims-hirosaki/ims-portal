<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

use IMS\Module\Attendance\MonthlySummaryService;
use IMS\Module\Attendance\SalaryCycleSettings;
use IMS\Support\UserRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 車両借り上げの追加・削除（04 §3.2）。
 *
 * ・本人の分だけ。提出済み以降の月度は追加も削除もできない（§3.5。確定後は完全ロック）。
 * ・単価は入力時に決めてレコードに保存する（社員個別の単価があればそれを、無ければ組織共通単価）。
 * ・削除できるのは、まだ提出していない月度の自分の借り上げ行だけ（確定済みは削除できない。§7.3）。
 */
final class VehicleRentalService
{
    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|\WP_Error 成功時は保存したレコード
     */
    public static function create(int $user_id, array $input)
    {
        $price  = CommutePlanner::resolve_unit_price(UserRepository::get_travel_unit_price($user_id), GasolinePriceService::current_price());
        $result = VehicleRentalCalculator::build_row($user_id, $input, CommuteEditService::active_business_ids(), $price, CalcSettings::rounding_mode());
        if (isset($result['error'])) {
            return new \WP_Error($result['error'][0], $result['error'][1]);
        }
        $row = $result['row'];

        if (!self::is_editable($user_id, (string) $row['work_date'])) {
            return new \WP_Error('month_locked', 'この月度はすでに提出されているため、編集できません。');
        }
        if (!ExpenseRepository::insert($row)) {
            return new \WP_Error('db_error', '保存に失敗しました。');
        }
        return $row;
    }

    /**
     * 既存の借り上げの修正（日付・区間・距離・往復・事業）。
     *
     * ・単価は変えない（保存済みの単価で計算し直す。単価の変更はガソリン単価の変更画面で行う）。
     * ・日付を別の月度に動かす場合は、元の月度も新しい月度も編集できる状態であること。
     * ・今の事業が停止中でも、その事業のままなら他の項目を直せる。
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|\WP_Error 成功時は更新後のレコード
     */
    public static function update(int $user_id, int $expense_id, array $input)
    {
        $record = ExpenseRepository::find_by_id($expense_id, $user_id);
        if ($record === null || $record['expense_type'] !== 'vehicle_rental') {
            return new \WP_Error('not_found', '対象の借り上げが見つかりません。');
        }

        $active = CommuteEditService::active_business_ids();
        if ($record['business_id'] !== null) {
            $active[(int) $record['business_id']] = true;
        }
        $result = VehicleRentalCalculator::build_row($user_id, $input, $active, number_format((float) $record['unit_price'], 2, '.', ''), CalcSettings::rounding_mode());
        if (isset($result['error'])) {
            return new \WP_Error($result['error'][0], $result['error'][1]);
        }
        $row = $result['row'];

        if (!self::is_editable($user_id, (string) $record['work_date']) || !self::is_editable($user_id, (string) $row['work_date'])) {
            return new \WP_Error('month_locked', 'この月度はすでに提出されているため、編集できません。');
        }

        $columns = array_intersect_key($row, array_flip(['work_date', 'route_from', 'route_to', 'is_round_trip', 'business_id', 'distance_km', 'amount']));
        if (!ExpenseRepository::update($expense_id, $user_id, $columns)) {
            return new \WP_Error('db_error', '保存に失敗しました。');
        }
        return ExpenseRepository::find_by_id($expense_id, $user_id) ?? $record;
    }

    /** @return true|\WP_Error */
    public static function delete(int $user_id, int $expense_id)
    {
        $record = ExpenseRepository::find_by_id($expense_id, $user_id);
        if ($record === null || $record['expense_type'] !== 'vehicle_rental') {
            return new \WP_Error('not_found', '対象の借り上げが見つかりません。');
        }
        if (!self::is_editable($user_id, (string) $record['work_date'])) {
            return new \WP_Error('month_locked', 'この月度はすでに提出されているため、削除できません。');
        }
        return ExpenseRepository::delete_vehicle($expense_id, $user_id) ? true : new \WP_Error('db_error', '削除に失敗しました。');
    }

    private static function is_editable(int $user_id, string $work_date): bool
    {
        return MonthlySummaryService::is_editable($user_id, SalaryCycleSettings::year_month_for_date($work_date));
    }
}
