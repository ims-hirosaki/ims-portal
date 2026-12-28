<?php

declare(strict_types=1);

namespace IMS\Module\Attendance;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 03_attendance_management.md §5 の独自テーブルDDL（3a時点：事業マスタのみ）。
 *
 * `ims_register_schema` フィルタで Installer に寄与する（08 §5.2 準拠）。
 *
 * 手当マスタ（wp_allowance_masters）は要件定義書では本モジュール所有とされているが、
 * 実装は先行して 01_user_management モジュールが `allowance_masters` テーブルと
 * 管理画面（社員管理＞各種マスタ＞手当設定タブ）を完成させている。CLAUDE.md の
 * 「既存実装は依頼された箇所だけ変更する」方針に従い、ここでは重複定義しない
 * （引き継ぎ書_phase3a.md 確認時にユーザーに確認済み）。
 *
 * wp_daily_attendance は 3b、wp_project_hours は 3d、wp_monthly_summary は 3f で追加した
 * （下記）。
 *
 * dbDelta 互換の作法（Module\Timecard\Schema 等と同一）：
 * ・PRIMARY KEY の後は半角スペース2つ
 * ・INDEX ではなく KEY を使う
 * ・型・キーワードは小文字、1カラム1行
 *
 * テーブル基底名は要件定義書のDDLと完全一致させる（`ims_` 接頭辞は付けない）。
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

        // 事業マスタ（§2.3・§5.2）。03・04・05すべてが参照する共通マスター。
        $ddls[] = "CREATE TABLE {$p}businesses (
  business_id int(11) NOT NULL AUTO_INCREMENT,
  business_code varchar(20) NOT NULL,
  business_name varchar(100) NOT NULL,
  color_code varchar(7) NOT NULL,
  text_color varchar(7) DEFAULT NULL,
  client_name varchar(100) DEFAULT NULL,
  is_default_for_paid_leave tinyint(1) NOT NULL DEFAULT 0,
  is_active tinyint(1) NOT NULL DEFAULT 1,
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY  (business_id),
  UNIQUE KEY business_code (business_code)
) {$charset};";

        // 日次勤怠集計（§3.1・§5.3）。3bでは attendance_flag='none'（既定値）固定で書き込む。
        // hourly_leave_minutes・flagによる労働時間補正は 3c（勤怠フラグ管理）で接続する。
        // rounded_clock_in_minutes/rounded_clock_out_minutes は要件定義書に無い追加仕様
        // （ユーザー確認済み）。打刻ログの生の実時刻とは別に、勤怠管理上の丸め後時刻
        // （work_date 0時からの経過分）を保持する。WorkTimeCalculator 冒頭コメント参照。
        // remote_work は本人が月次勤務表で選んだ在宅の区分（§3.6。5ac-1）。勤怠フラグとは別に持つ。
        // overtime_approved / overtime_approved_minutes は 05 の残業申請の決裁完了で書く（05 §4.1。5k）。
        // note は 05 の遅刻・早退申請の決裁完了で「[申請番号N] …」の行を追記する（5k）。
        $ddls[] = "CREATE TABLE {$p}daily_attendance (
  id int(11) NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  work_date date NOT NULL,
  attendance_flag enum('none','paid_leave','hourly_leave','half_day_am','half_day_pm','holiday_work','legal_substitute','scheduled_substitute') NOT NULL DEFAULT 'none',
  hourly_leave_minutes int(11) DEFAULT NULL,
  scheduled_minutes int(11) NOT NULL,
  rounded_clock_in_minutes int(11) DEFAULT NULL,
  rounded_clock_out_minutes int(11) DEFAULT NULL,
  actual_minutes int(11) DEFAULT NULL,
  overtime_legal_min int(11) DEFAULT NULL,
  overtime_illegal_min int(11) DEFAULT NULL,
  late_night_minutes int(11) DEFAULT NULL,
  remote_work enum('none','full','half') NOT NULL DEFAULT 'none',
  overtime_approved tinyint(1) NOT NULL DEFAULT 0,
  overtime_approved_minutes int(11) DEFAULT NULL,
  note text DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY unique_user_date (user_id,work_date)
) {$charset};";

        // 事業別時間実績（§3.3・§5.4）。「時間帯（開始〜終了）」単位で記録する。
        // start_time/end_time は MySQL の time型（最大838:59:59）をそのまま利用し、
        // 日をまたぐ勤務（例：22:00出勤〜翌2:00退勤）は '26:00:00' のように24時を超えた
        // 表記で保存する（ProjectHourCalculator が変換を担う）。
        $ddls[] = "CREATE TABLE {$p}project_hours (
  id int(11) NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  work_date date NOT NULL,
  business_id int(11) NOT NULL,
  start_time time NOT NULL,
  end_time time NOT NULL,
  minutes int(11) NOT NULL,
  is_auto_assigned tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY idx_user_date (user_id,work_date),
  KEY idx_business_date (business_id,work_date)
) {$charset};";

        // snapshot_travel：04（交通費・車両借り上げ）の事業別集計のスナップショット（DB_VERSION 14。04 §3.4「confirmed 後は
        // wp_monthly_summary のスナップショットに含めて固定する」。ユーザー確認済み）。最終承認で記録し、確定の取り消しで空に戻す
        // （snapshot_base_salary / snapshot_allowances と同じ扱い）。4r は列の追加だけで、記録は 4s で行う。
        // snapshot_remote_allowance：在宅ワーク手当（日数・日額・金額。§3.6。5ac-4）。snapshot_travel と同じ扱い。
        // 月次締め・提出・承認（§3.4・§3.5・§5.5）。
        // total_* は提出時（3f）に確定する集計値。snapshot_* は最終承認（confirmed）確定時
        // にのみ書き込む（3g。MonthlySummaryService::final_approve()）。
        // 列名は要件定義書のDDL（§5.5）では year_month だが、YEAR_MONTH は
        // MySQL/MariaDBの予約語（INTERVAL指定子）で、無予約語のまま使うとCREATE TABLE自体が
        // 構文エラーになる（実機で確認）。同じ意味の target_year_month に変更した
        // （実装側の都合による差分。要件定義書の意図＝「対象年月」は変えていない）。
        $ddls[] = "CREATE TABLE {$p}monthly_summary (
  id int(11) NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  target_year_month char(7) NOT NULL,
  status enum('draft','submitted','checked','rejected_by_checker','rejected_by_admin','confirmed') NOT NULL DEFAULT 'draft',
  total_work_days int(11) DEFAULT NULL,
  total_actual_minutes int(11) DEFAULT NULL,
  total_overtime_legal int(11) DEFAULT NULL,
  total_overtime_illegal int(11) DEFAULT NULL,
  total_late_night_min int(11) DEFAULT NULL,
  total_paid_leave_days decimal(4,1) DEFAULT NULL,
  snapshot_base_salary int(11) DEFAULT NULL,
  snapshot_allowances json DEFAULT NULL,
  snapshot_travel json DEFAULT NULL,
  snapshot_remote_allowance json DEFAULT NULL,
  submitted_at datetime DEFAULT NULL,
  first_approved_by bigint(20) unsigned DEFAULT NULL,
  first_approved_at datetime DEFAULT NULL,
  final_approved_by bigint(20) unsigned DEFAULT NULL,
  final_approved_at datetime DEFAULT NULL,
  last_rejected_by bigint(20) unsigned DEFAULT NULL,
  last_rejected_at datetime DEFAULT NULL,
  rejection_comment text DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY unique_user_month (user_id,target_year_month)
) {$charset};";

        // 確定（最終承認）の取り消し記録（3n。要件定義書 §3.5 の追記。ユーザー確認済み）。
        // 取り消しのたびに1行追記し、更新・削除はしない（監査用）。取り消すと wp_monthly_summary の
        // final_approved_* / snapshot_* は空に戻るため、取り消し前の値をここに写して残す。
        $ddls[] = "CREATE TABLE {$p}monthly_confirmation_cancellations (
  id int(11) NOT NULL AUTO_INCREMENT,
  monthly_summary_id int(11) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  target_year_month char(7) NOT NULL,
  returned_status varchar(30) NOT NULL,
  cancel_reason text NOT NULL,
  cancelled_by bigint(20) unsigned NOT NULL,
  cancelled_at datetime NOT NULL,
  prev_final_approved_by bigint(20) unsigned DEFAULT NULL,
  prev_final_approved_at datetime DEFAULT NULL,
  prev_snapshot_base_salary int(11) DEFAULT NULL,
  prev_snapshot_allowances json DEFAULT NULL,
  prev_snapshot_remote_allowance json DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  KEY idx_user_month (user_id,target_year_month),
  KEY idx_summary (monthly_summary_id)
) {$charset};";

        // 在宅ワーク手当の日額（全社共通。§2.5・§5.6。5ac-3）。変更のたびに1行追記し、更新・削除はしない（変更履歴を兼ねる）。
        $ddls[] = "CREATE TABLE {$p}ims_remote_allowance_rates (
  id int(11) NOT NULL AUTO_INCREMENT,
  full_amount int(11) NOT NULL,
  half_amount int(11) NOT NULL,
  apply_from char(7) NOT NULL,
  changed_by bigint(20) unsigned NOT NULL,
  changed_at datetime NOT NULL,
  PRIMARY KEY  (id)
) {$charset};";

        return $ddls;
    }

    /** 事業マスタテーブルの物理名。 */
    public static function businesses_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'businesses';
    }

    /** 日次勤怠集計テーブルの物理名。 */
    public static function daily_attendance_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'daily_attendance';
    }

    /** 事業別時間実績テーブルの物理名。 */
    public static function project_hours_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'project_hours';
    }

    /** 確定の取り消し記録テーブルの物理名（3n）。 */
    public static function confirmation_cancellations_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'monthly_confirmation_cancellations';
    }

    /** 在宅ワーク手当の日額テーブルの物理名（5ac-3）。 */
    public static function remote_allowance_rates_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'ims_remote_allowance_rates';
    }

    /** 月次締め・提出・承認テーブルの物理名。 */
    public static function monthly_summary_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'monthly_summary';
    }
}
