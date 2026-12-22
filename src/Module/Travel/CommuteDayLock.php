<?php

declare(strict_types=1);

namespace IMS\Module\Travel;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 通勤レコードの作成・分割・統合・変更を、社員×日付ごとに1つずつ行うための排他（04 §7.1。Phase 5ab-2・修正管理表 A25）。
 *
 * 「1人1日1件（往路・復路に分けた日は2件）」はアプリケーション層で守る決まり（DDL の UNIQUE ではない）。
 * 「無いことを確かめる → 追加する」の間に別の処理が割り込むと2件できるため、確認から保存までをこの中で行う。
 * まだ存在しない行は行ロックできないので、打刻（Timecard\Repository::lock_user_punches）と同じく MySQL の名前付きロックを使う。
 * 日付ごとに分けるのは、複数日をまとめて書き換える決裁の処理と、互いに待ち合わないようにするため。
 */
final class CommuteDayLock
{
    private const TIMEOUT_SEC = 3;

    /**
     * 排他を取って $fn を実行し、その戻り値を返す。時間内に取れなければ $fn を実行せず $busy を返す。
     * $fn の中で、判断に使うレコードを読み直すこと（待っている間に変わっていることがあるため）。
     *
     * @template T
     * @param callable():T $fn
     * @param T            $busy
     * @return T
     */
    public static function run(int $user_id, string $work_date, callable $fn, mixed $busy): mixed
    {
        global $wpdb;
        $name = self::name($user_id, $work_date);
        // GET_LOCK は 1=取得 / 0=時間切れ / NULL=エラー
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, self::TIMEOUT_SEC)) !== 1) {
            return $busy;
        }
        try {
            return $fn();
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /** ロック名（64文字まで）。名前は MySQL サーバー全体で共有されるため、DB名と接頭辞のハッシュを混ぜる。 */
    public static function name(int $user_id, string $work_date): string
    {
        global $wpdb;
        return 'ims_commute_' . substr(md5((string) ($wpdb->dbname ?? '') . '|' . $wpdb->prefix), 0, 12) . '_' . $user_id . '_' . $work_date;
    }
}
