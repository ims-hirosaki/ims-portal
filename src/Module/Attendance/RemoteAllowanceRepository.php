<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 在宅ワーク手当の日額（wp_ims_remote_allowance_rates。03 §5.6）の読み書き。
 * 変更のたびに1行追記し、更新・削除はしない（変更履歴を兼ねる）。
 */
final class RemoteAllowanceRepository
{
    /** @return array<int, array<string, mixed>> 新しい順 */
    public static function history(): array
    {
        global $wpdb;
        return $wpdb->get_results('SELECT * FROM ' . Schema::remote_allowance_rates_table() . ' ORDER BY id DESC', ARRAY_A) ?: [];
    }

    /** @return array{full:int, half:int}|null 未設定なら null */
    public static function rates_for_month(string $year_month): ?array
    {
        return RemoteAllowanceCalculator::rates_for_month(self::history(), $year_month);
    }

    public static function add(int $full, int $half, string $apply_from, int $changed_by): bool
    {
        global $wpdb;
        return $wpdb->insert(Schema::remote_allowance_rates_table(), [
            'full_amount' => $full,
            'half_amount' => $half,
            'apply_from'  => $apply_from,
            'changed_by'  => $changed_by,
            'changed_at'  => current_time('mysql'),
        ]) !== false;
    }
}
