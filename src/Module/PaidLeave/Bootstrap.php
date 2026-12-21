<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 09_paid_leave（有給休暇管理）モジュールのエントリポイント。
 *
 * 5z-2：骨格と設定画面（PaidLeaveSettings・AdminSettingsPage。09 §3.1）。
 * 5z-3：計算（GrantScheduleCalculator・GrantDaysCalculator・LeaveUsage・BalanceCalculator・FiveDayObligationCalculator・HourlyAllowanceCalculator。09 §4）。まだ画面からは呼ばない。
 *
 * 依存の向き：09 は 01（社員情報）・03（勤怠フラグ）を読むだけ。05 は 09 の計算を呼ぶ。03 は 09 を知らない。
 * ims-portal.php の boot() から Bootstrap::init() を呼ぶ。
 */
final class Bootstrap
{
    public static function init(): void
    {
        if (is_admin()) {
            AdminSettingsPage::init(); // 有給管理 > 設定（5z-2）
        }
    }
}
