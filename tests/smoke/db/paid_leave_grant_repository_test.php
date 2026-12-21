<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5z-4 有給の付与の記録（実DB）：移行時の残日数をまとめて保存・取り込み済みの判定・失敗したら1件も残さない
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
mysqli_report(MYSQLI_REPORT_OFF);
require __DIR__ . '/miniwpdb.php'; $wpdb = new MiniWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
class WP_Error { public $code; function __construct($c, $m = '') { $this->code = $c; } }
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/Schema.php';
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/GrantRepository.php';
use IMS\Module\PaidLeave\GrantRepository as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$wpdb->query('DELETE FROM wp_ims_paid_leave_grants');

$rows = [
    ['user_id' => 2, 'grant_date' => '2025-04-01', 'expires_on' => '2027-03-31', 'granted_days' => 3.0, 'granted_hours' => 5],
    ['user_id' => 2, 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => 11.0, 'granted_hours' => 0],
    ['user_id' => 3, 'grant_date' => '2026-10-01', 'expires_on' => '2028-09-30', 'granted_days' => 0.5, 'granted_hours' => 0],
];
t('3件保存', R::insert_openings($rows, 9, '2027-03-01 10:00:00'), 3);
$g = R::for_user(2);
t('社員2の付与（古い順）', array_map(fn($r) => [$r['grant_type'], $r['grant_date'], $r['expires_on'], $r['granted_days'], (int) $r['granted_hours'], (int) $r['created_by'], $r['voided_at']], $g), [
    ['opening', '2025-04-01', '2027-03-31', '3.0', 5, 9, null],
    ['opening', '2026-04-01', '2028-03-31', '11.0', 0, 9, null],
]);
t('0.5日も保存できる', R::for_user(3)[0]['granted_days'], '0.5');
$keys = R::active_opening_keys([2, 3, 4]); sort($keys);
t('取り込み済みの「社員|付与日」', $keys, ['2|2025-04-01', '2|2026-04-01', '3|2026-10-01']);
$wpdb->query("UPDATE wp_ims_paid_leave_grants SET voided_at = '2027-03-02 00:00:00' WHERE user_id = 3");
t('取り消したものは数えない', R::active_opening_keys([3]), []);
t('社員の指定が無ければ空', R::active_opening_keys([]), []);

// 途中で失敗したら1件も残さない（付与日が日付でない行で INSERT を失敗させる）
$before = (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_ims_paid_leave_grants');
$wpdb->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
$bad = [['user_id' => 4, 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => 1.0, 'granted_hours' => 0], ['user_id' => 4, 'grant_date' => 'x', 'expires_on' => '2028-03-31', 'granted_days' => 1.0, 'granted_hours' => 0]];
$r = R::insert_openings($bad, 9, '2027-03-01 10:00:00');
t('失敗はエラーで返す', $r instanceof WP_Error, true);
t('1件も残さない', (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_ims_paid_leave_grants'), $before);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
