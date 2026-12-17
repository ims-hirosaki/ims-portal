<?php

declare(strict_types=1);

namespace IMS\Module\Approval;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 05 の初期データ投入（`ims_seed_initial_data`。有効化時・DB_VERSION 更新時に Installer が呼ぶ）。
 * 申請種別マスタに初期の6種別のうち未登録のものだけを入れる（べき等。判定は ApprovalTypeCatalog::missing()）。
 * 承認ルートは初期登録しない（§2.2「administrator のみが設定できる」。5d の設定画面で登録する）。
 */
final class Seeder
{
    public static function seed_types(): void
    {
        global $wpdb;
        $table = Schema::types_table();

        $existing = $wpdb->get_col("SELECT type_code FROM {$table}");
        if (!is_array($existing)) {
            return; // テーブルが無い（DDL が失敗した）ときは何もしない
        }

        foreach (ApprovalTypeCatalog::missing($existing) as $row) {
            $wpdb->insert($table, [
                'type_code'  => $row['type_code'],
                'type_name'  => $row['type_name'],
                'is_active'  => 1,
                'sort_order' => $row['sort_order'],
            ]);
        }
    }
}
