<?php

declare(strict_types=1);

namespace IMS\Module\PaidLeave;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 09_paid_leave.md §7 の独自テーブルDDL。`ims_register_schema` フィルタで Installer に寄与する。
 * dbDelta 互換の作法は他モジュールの Schema と同じ（PRIMARY KEY の後は半角スペース2つ・KEY・型は小文字）。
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

        // 有給の付与の記録（§7.1）。1回の付与を1行。物理削除しない（取り消しは voided_at）。
        $ddls[] = "CREATE TABLE {$p}ims_paid_leave_grants (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  leave_kind varchar(20) NOT NULL DEFAULT 'annual',
  grant_type varchar(20) NOT NULL,
  grant_date date NOT NULL,
  expires_on date NOT NULL,
  granted_days decimal(4,1) NOT NULL,
  granted_hours smallint(5) unsigned NOT NULL DEFAULT 0,
  calculated_days decimal(4,1) DEFAULT NULL,
  service_months smallint(5) unsigned DEFAULT NULL,
  weekly_work_days tinyint(3) unsigned DEFAULT NULL,
  annual_work_days smallint(5) unsigned DEFAULT NULL,
  weekly_work_hours decimal(5,2) DEFAULT NULL,
  is_proportional tinyint(1) NOT NULL DEFAULT 0,
  note varchar(255) DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  voided_at datetime DEFAULT NULL,
  voided_by bigint(20) unsigned DEFAULT NULL,
  void_reason varchar(255) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY user_grant (user_id,grant_date),
  KEY expires_on (expires_on)
) {$charset};";

        return $ddls;
    }

    public static function grants_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'ims_paid_leave_grants';
    }
}
