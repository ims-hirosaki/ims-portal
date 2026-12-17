<?php

declare(strict_types=1);

namespace IMS\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 入れ子にできるトランザクション（Phase 5j-3）。
 *
 * MySQL/MariaDB は、トランザクションの途中で START TRANSACTION を実行すると、それまでの内容を黙って確定（COMMIT）してしまう。
 * 稟議の決裁完了（05 §4.1・§8.1）は、勤怠フラグの書き換えや事業別時間の自動割り当てを「1つのトランザクション」で行い、
 * 失敗したら全体を戻す必要がある。その中から呼ばれる処理（ProjectHourRepository::replace_day など）も単独で呼ばれたときは
 * 自分でトランザクションを張るため、このクラスで「いちばん外側だけが実際に開始・確定する」ようにする。
 *
 * ・begin()    … いちばん外側のときだけ START TRANSACTION。
 * ・commit()   … いちばん外側のときだけ COMMIT。途中で内側が rollback() していたら、COMMIT せずに全体を戻して false。
 * ・rollback() … いちばん外側なら ROLLBACK。内側なら「全体を戻す」印だけ付ける（外側の commit() が失敗する）。
 */
final class DbTransaction
{
    private static int $depth = 0;
    private static bool $rollback_only = false;

    public static function begin(): void
    {
        global $wpdb;
        if (self::$depth === 0) {
            self::$rollback_only = false;
            $wpdb->query('START TRANSACTION');
        }
        self::$depth++;
    }

    /** @return bool 確定できたか（内側では、外側の失敗が決まっていなければ true） */
    public static function commit(): bool
    {
        global $wpdb;
        if (self::$depth === 0) {
            return false;
        }
        self::$depth--;
        if (self::$depth > 0) {
            return !self::$rollback_only;
        }
        if (self::$rollback_only) {
            $wpdb->query('ROLLBACK');
            self::$rollback_only = false;
            return false;
        }
        return $wpdb->query('COMMIT') !== false;
    }

    public static function rollback(): void
    {
        global $wpdb;
        if (self::$depth === 0) {
            return;
        }
        self::$depth--;
        if (self::$depth > 0) {
            self::$rollback_only = true;
            return;
        }
        $wpdb->query('ROLLBACK');
        self::$rollback_only = false;
    }

    public static function in_progress(): bool
    {
        return self::$depth > 0;
    }
}
