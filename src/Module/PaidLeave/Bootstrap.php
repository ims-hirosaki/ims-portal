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
 * 5z-3：計算（GrantScheduleCalculator・GrantDaysCalculator・LeaveUsage・BalanceCalculator・FiveDayObligationCalculator・HourlyAllowanceCalculator。09 §4）。
 * 5z-4：付与の記録のテーブル（Schema・GrantRepository）と、移行時の残日数の取り込み（OpeningImportCalculator・AdminImportPage。§5.4）。
 * 5z-8：本人の画面（StaffLeaveSummary・StaffPortal。§5.1）。勤怠画面の「有給」タブ（03 のフィルタで寄与）と「有給」タイルのバッジ。
 * 5z-7：付与の確認（DueGrantCalculator・DueGrantService・AdminGrantsPage。§5.3）。出勤率を人事担当者が確かめて、まとめて付与する／付与しない理由を残す。
 * 5z-6：付与の取消と会社独自の追加付与（GrantEditRule・AdminGrantActions。§5.5）と、付与があるときに管理を始めた日を変えさせない（§3.1）。
 * 5z-5：有給の一覧・社員ごとの詳細・管理簿の印刷・CSV（EmployeeLeaveStatus・PaidLeaveStatusService・LedgerCsvBuilder・AdminListPage。§5.2・§5.5）。見るだけ。
 *
 * 依存の向き：09 は 01（社員情報）・03（勤怠フラグ）を読むだけ。05 は 09 の計算を呼ぶ。03 は 09 を知らない。
 * ims-portal.php の boot() から Bootstrap::init() を呼ぶ。
 */
final class Bootstrap
{
    public static function init(): void
    {
        add_filter('ims_register_schema', [Schema::class, 'contribute']); // 付与の記録（5z-4）
        StaffPortal::init(); // 勤怠画面の「有給」タブ・ダッシュボードの「有給」タイル（5z-8）
        DashboardNotice::init(); // ダッシュボードのお知らせ（年5日・有効期限・付与待ち。5z-11）

        if (is_admin()) {
            AdminListPage::init();     // 有給管理（親メニュー）> 有給の一覧・詳細・印刷・CSV（5z-5）
            AdminGrantsPage::init();   // 有給管理 > 付与の確認（5z-7）
            AdminGrantActions::init(); // 社員ごとの詳細からの付与の取消・追加付与（5z-6）
            AdminImportPage::init();   // 有給管理 > 残日数の取り込み（5z-4）
            AdminSettingsPage::init(); // 有給管理 > 設定（5z-2）
        }
    }
}
