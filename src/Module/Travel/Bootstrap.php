<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 04_travel_expenses（交通費・車両借上げ）モジュールのエントリポイント。
 *
 * 4a：テーブル（wp_travel_expenses・wp_gasoline_price_history）、金額計算（ExpenseCalculator）、
 * 距離の丸め設定の保存（CalcSettings）。4b：その設定画面（AdminCalcRulesPage）。
 * 4c：ガソリン単価の変更履歴と一括再計算（GasolinePriceCalculator・GasolinePriceService・AdminGasolinePricePage）。
 * 4t：通勤を往路・復路の2件に分けて事業を選べる（CommuteEditService::split/merge・commute_leg）。
 * 4s：最終承認で事業別集計を固定し、確定後の集計表はそれを使う（StatementExpenses）。
 * 4q：根拠（出勤打刻・有給）が無くなった日の通勤レコードの削除（CommuteService。提出前の月度のみ）。
 * 4m：車両借り上げ行の修正（VehicleRentalService::update・REST・タブの「修正」）。
 * 4l：印刷用の交通費・車両借り上げ明細（TravelPrintPage。確定済みの月度だけ）。
 * 4k：確定済みデータの交通費・車両借り上げCSV（TravelCsvBuilder・TravelCsvExportService・TravelCsvExportPage）。
 * 4j：管理者の確認画面（勤怠管理 > 勤務表の確認）に交通費・車両借り上げのタブ（閲覧のみ。TravelTabView・VehicleTabView を読み取り専用で再利用）。
 * 4i：集計表タブへ事業別内訳を渡す（StatementExpensesCalculator・StatementExpenses）。
 * 4h：車両借り上げの入力・タブ（VehicleRentalCalculator・VehicleRentalService・VehicleTabCalculator・VehicleTabView）。
 * 4g：月次提出時に、通勤の交通費で事業が未設定なら提出をブロック（SubmitCheck）。
 * 4f：事業の選択・往復/片道の変更とサジェスト（BusinessSuggester・CommuteEditCalculator・CommuteEditService・RestController）。
 * 4e：スタッフ画面の「交通費」タブ（TravelTabCalculator・TravelTabView）。
 * 4d：通勤交通費の自動生成（CommutePlanner・CommuteService・ExpenseRepository）。
 *
 * ims-portal.php の boot() から Bootstrap::init() を呼ぶ。
 */
final class Bootstrap
{
    public static function init(): void
    {
        add_filter('ims_register_schema', [Schema::class, 'contribute']);

        // 通勤交通費の自動生成（4d。§3.1）。打刻・勤怠フラグの変更は管理画面の外でも起きるので is_admin() の外で登録する。
        add_action('ims_timecard_punched', [CommuteService::class, 'on_punched'], 10, 3);          // 出勤打刻
        add_action('ims_timecard_punch_added', [CommuteService::class, 'on_day_changed'], 10, 2);  // 打刻の追加（出勤の追加を含む）
        add_action('ims_timecard_punch_voided', [CommuteService::class, 'on_day_changed'], 10, 2); // 打刻の取り消し（出勤が無くなった日の通勤費を片付ける。4q）
        add_action('ims_attendance_flag_changed', [CommuteService::class, 'on_day_changed'], 10, 2); // 勤怠フラグの変更
        add_action('ims_attendance_remote_work_changed', [CommuteService::class, 'on_day_changed'], 10, 2); // 在宅の区分の変更（5ac-2）

        add_action(\IMS\Module\User\TravelConditionRepository::HOOK, [TravelConditionService::class, 'on_changed'], 10, 2); // 社員の単価・通勤距離の変更（A12）

        add_filter('ims_monthly_summary_submit_check', [SubmitCheck::class, 'filter'], 10, 3); // 月次提出時のチェック（4g）
        add_filter('ims_monthly_summary_final_snapshot', [StatementExpenses::class, 'snapshot_filter'], 10, 3); // 最終承認で事業別集計を固定（4s）
        add_filter('ims_monthly_statement_expenses', [StatementExpenses::class, 'filter'], 10, 3); // 集計表タブへ事業別内訳を渡す（4i）
        RestController::init(); // 書き込みAPI（4f）。rest_api_init は管理画面でも走るので is_admin() の外
        TravelTabView::init(); // スタッフ画面の「交通費」タブ（4e）。ポータル画面なので is_admin() の外

        add_action('ims_attendance_grid_admin_head_actions', [TravelPrintPage::class, 'render_button'], 10, 2); // 勤務表の確認の見出しに印刷ボタン（4l）

        if (is_admin()) {
            AdminCalcRulesPage::init(); // ポータル設定 > 交通費の計算ルール（4b）
            TravelPrintPage::init();        // 印刷用の交通費・車両借り上げ明細（4l）
            TravelCsvExportPage::init();    // 月次提出状況のダウンロード欄に交通費CSV（4k）
            AdminGasolinePricePage::init(); // ポータル設定 > ガソリン単価の変更（4c）
        }
    }
}
