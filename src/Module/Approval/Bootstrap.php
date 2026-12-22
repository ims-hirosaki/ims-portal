<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 05_approval_workflow（稟議・承認フロー）モジュールのエントリポイント。
 *
 * 5b：テーブル（wp_approval_types・wp_approval_routes・wp_approvals・wp_approval_meta・wp_approval_logs）と、
 *     申請種別の初期6種別の登録（ApprovalTypeCatalog・Seeder）。画面・API はまだ無い。
 * 5c：承認者の並びの決定（ApprovalRouteResolver）とステータス遷移・操作の権限の判定（ApprovalStateMachine）。
 *     どちらも純粋関数で、まだどこからも呼ばれない（5f 以降の画面・処理が使う）。
 * 5d：「社員管理 > 承認ルート設定」画面（AdminRoutesPage・RouteEditCalculator・RouteRepository。administrator のみ）。
 * 5e：「ポータル設定 > 稟議の設定」画面の「申請の種類」ブロック（AdminSettingsPage・TypeEditCalculator・TypeRepository。人事以上）。
 * 5f-1：スタッフの申請画面 /portal/approval/ の新規申請タブ（ApprovalPage）と下書きの保存・削除
 * 5f-2：提出（承認者を提出時点で固定し、審査中にする）
 * 5g ：申請履歴タブ（一覧・取り下げ・差し戻しの再提出）。承認ログに「提出」を追加
 * 5h ：承認待ちタブ（承認待ち一覧・決裁詳細。承認・差し戻し・却下）
 * 5i ：Google Chat 通知（提出・承認・決裁完了・差し戻し・却下）と、稟議の設定画面の通知先の設定
 *     （ApprovalFormDefinition・ApprovalService・ApprovalRepository・RestController）。
 *
 * ims-portal.php の boot() から Bootstrap::init() を呼ぶ。
 */
final class Bootstrap
{
    public static function init(): void
    {
        add_filter('ims_register_schema', [Schema::class, 'contribute']);
        add_action('ims_seed_initial_data', [Seeder::class, 'seed_types']);
        ApprovalPage::init();   // /portal/approval/（5f-1）。ポータル画面なので is_admin() の外
        RestController::init(); // 下書きの保存・削除（5f-1）・提出（5f-2）。rest_api_init は管理画面でも走るので is_admin() の外
        ApprovalNotifier::init(); // Chat 通知（5i）。REST の処理から呼ばれるので is_admin() の外
        PaidLeaveGuard::init();   // 有給と勤怠の食い違いの防止（5j-2）。提出は REST から呼ばれるので is_admin() の外
        AttendanceRecordLinkage::init(); // 遅刻早退・残業の決裁完了で勤怠に記録（5k）。is_admin() の外
        OvertimeDivergenceAlert::init(); // 退勤打刻のときの残業時間のずれのアラート（5n-2）。打刻の REST から呼ばれるので is_admin() の外
        ApprovalDashboard::init();       // ダッシュボードのタイル・件数・ステータスカード（5o-1）。summary は REST なので is_admin() の外
        PaidLeaveTravelNotice::init();   // 有給で通勤交通費を0円にしたお知らせ（5o-3）。決裁は REST から呼ばれるので is_admin() の外
        ExpenseClaimLinkage::init();     // 経費精算・出張手当の決裁完了で事業別経費に記録（5m-2）。is_admin() の外
        ReceiptCleanup::init();          // 申請に付けなかった領収書の掃除（5ab-8）。WP-Cron から呼ばれるので is_admin() の外

        if (is_admin()) {
            AdminRoutesPage::init(); // 社員管理 > 承認ルート設定（5d）
            AdminApprovalsPage::init(); // 社員管理 > 稟議管理（5l-1）
            AdminSettingsPage::init(); // ポータル設定 > 稟議の設定（5e：申請の種類／5i：通知の設定）
        }
    }
}
