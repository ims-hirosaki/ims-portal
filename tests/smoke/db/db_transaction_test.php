<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/');
// 5j-3 入れ子にできるトランザクション（実DB。DbTransaction）：内側は開始・確定しない／内側の失敗で外側も戻る
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
$wpdb = new MiniWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
use IMS\Support\DbTransaction as T;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$wpdb->query('DROP TABLE IF EXISTS wp_txn_test');
$wpdb->query('CREATE TABLE wp_txn_test (v int NOT NULL) ENGINE=InnoDB');
$cnt = fn() => (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_txn_test');
$ins = fn($v) => $wpdb->insert('wp_txn_test', ['v' => $v]);

T::begin(); $ins(1); t('単独：確定できる', T::commit(), true); t('単独：書いた', $cnt(), 1);
T::begin(); $ins(2); T::rollback(); t('単独：戻すと残らない', $cnt(), 1);
t('外側が無い commit は false', T::commit(), false);

T::begin(); $ins(3);
  T::begin(); $ins(4); t('内側の commit は true', T::commit(), true);
  t('内側の commit では確定しない（トランザクション中のまま）', (int) $wpdb->get_var('SELECT @@in_transaction'), 1);
t('外側の commit で確定', T::commit(), true); t('入れ子：両方書いた', $cnt(), 3);

T::begin(); $ins(5);
  T::begin(); $ins(6); T::rollback();
  t('内側が戻したあとも外側のトランザクションは続く', [T::in_progress(), (int) $wpdb->get_var('SELECT @@in_transaction')], [true, 1]);
t('内側が戻したら外側の commit は false', T::commit(), false);
t('内側の失敗で外側の分も残らない', $cnt(), 3);

T::begin(); $ins(7);
  T::begin(); $ins(8); T::commit();
T::rollback();
t('外側が戻せば内側の分も残らない', $cnt(), 3);
t('終わったらトランザクション外', T::in_progress(), false);

T::begin(); $ins(9); t('前の失敗の印は持ち越さない', T::commit(), true);
$wpdb->query('DROP TABLE wp_txn_test');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
