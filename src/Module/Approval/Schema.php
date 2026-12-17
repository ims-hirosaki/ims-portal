<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 05_approval_workflow.md §6 の独自テーブルDDL。`ims_register_schema` フィルタで Installer に寄与する。
 *
 * 要件定義書の DDL を dbDelta 互換の書き方に直したもの（列・型・既定値は要件定義書どおり）：
 * ・PRIMARY KEY の後は半角スペース2つ、INDEX ではなく KEY、型は小文字、1カラム1行。
 * ・`type_code ... UNIQUE` は `UNIQUE KEY type_code (type_code)` に書き換えた（dbDelta は列定義の中の UNIQUE を扱えない）。
 *
 * §6.6 wp_expense_claims（5m-2）：列名 year_month は MySQL の予約語のため target_year_month にした（2026-12-17 ユーザー確認済み。
 * wp_monthly_summary と同じ名前）。取消のときに申請から行を探せるよう KEY idx_approval_id を足した。
 *
 * 承認ログ（wp_approval_logs）と申請（wp_approvals・wp_approval_meta）は監査証跡として物理削除しない（§6.5・§8.4）。
 */
final class Schema
{
    /**
     * @param string[] $ddls
     * @return string[]
     */
    public static function contribute(array $ddls): array
    {
        global $wpdb;
        $p       = $wpdb->prefix;
        $charset = $wpdb->get_charset_collate();

        // 申請種別マスタ（§6.1・§2.1）。初期の6種別は Seeder が入れる。
        $ddls[] = "CREATE TABLE {$p}approval_types (
  id int(11) NOT NULL AUTO_INCREMENT,
  type_code varchar(50) NOT NULL,
  type_name varchar(100) NOT NULL,
  is_active tinyint(1) NOT NULL DEFAULT 1,
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY type_code (type_code)
) {$charset};";

        // 承認ルートマスタ（§6.2・§2.2）。approver_user_id は specific_user のときだけ使う。
        $ddls[] = "CREATE TABLE {$p}approval_routes (
  id int(11) NOT NULL AUTO_INCREMENT,
  approval_type_id int(11) NOT NULL,
  step_order int(11) NOT NULL,
  approver_type enum('specific_user','first_approver','final_approver') NOT NULL,
  approver_user_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY idx_type_step (approval_type_id,step_order)
) {$charset};";

        // 稟議の親テーブル（§6.3・§3.2）。total_steps は提出時に確定・固定する。
        $ddls[] = "CREATE TABLE {$p}approvals (
  id int(11) NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  approval_type_id int(11) NOT NULL,
  status enum('draft','pending','confirmed','rejected','dismissed','withdrawn','cancelled') NOT NULL DEFAULT 'draft',
  current_step int(11) NOT NULL DEFAULT 1,
  total_steps int(11) NOT NULL DEFAULT 1,
  submitted_at datetime DEFAULT NULL,
  confirmed_at datetime DEFAULT NULL,
  cancelled_at datetime DEFAULT NULL,
  cancelled_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY idx_user_status (user_id,status),
  KEY idx_type_status (approval_type_id,status)
) {$charset};";

        // 稟議のカスタムフィールド（縦持ち。§6.4）。申請種別ごとの入力項目・連動の記録を持つ。
        $ddls[] = "CREATE TABLE {$p}approval_meta (
  id int(11) NOT NULL AUTO_INCREMENT,
  approval_id int(11) NOT NULL,
  meta_key varchar(100) NOT NULL,
  meta_value longtext DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY idx_approval_key (approval_id,meta_key)
) {$charset};";

        // 承認ログ（監査証跡。§6.5）。削除しない。
        // 'submitted'（提出・再提出）は §6.5 に無いが、§5.1.2 の「誰がいつ提出したか」を再提出の分まで残すために足した
        // （5g。2026-12-17 ユーザー確認済み）。提出の行の step_order は 0、approver_id は申請者。
        $ddls[] = "CREATE TABLE {$p}approval_logs (
  id int(11) NOT NULL AUTO_INCREMENT,
  approval_id int(11) NOT NULL,
  step_order int(11) NOT NULL,
  approver_id bigint(20) unsigned NOT NULL,
  action enum('submitted','step_approved','final_approved','rejected','dismissed','withdrawn','cancelled') NOT NULL,
  comment text DEFAULT NULL,
  acted_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY idx_approval_id (approval_id)
) {$charset};";

        // 経費精算・出張手当の事業別集計（§6.6。5m-2）。決裁完了で1行作り、管理者取消では is_cancelled = 1 にする（消さない）。
        // target_year_month は月度（給与の締め日で区切る）：経費精算は発生日、出張手当は対象期間の終了日で決める。
        $ddls[] = "CREATE TABLE {$p}expense_claims (
  id int(11) NOT NULL AUTO_INCREMENT,
  approval_id int(11) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  business_id int(11) NOT NULL,
  target_year_month char(7) NOT NULL,
  amount int(11) NOT NULL,
  claim_type enum('expense','trip_allowance') NOT NULL,
  is_cancelled tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY idx_business_month (business_id,target_year_month),
  KEY idx_user_month (user_id,target_year_month),
  KEY idx_approval_id (approval_id)
) {$charset};";

        return $ddls;
    }

    public static function expense_claims_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'expense_claims';
    }

    public static function types_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'approval_types';
    }

    public static function routes_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'approval_routes';
    }

    public static function approvals_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'approvals';
    }

    public static function meta_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'approval_meta';
    }

    public static function logs_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'approval_logs';
    }
}
