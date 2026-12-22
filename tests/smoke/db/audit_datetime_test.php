<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5ab-14 監査用の日時は、データベースの時計ではなくサイトの時刻で入る（実DB。修正管理表 A41）
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3)); define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
require __DIR__ . '/miniwpdb.php'; $wpdb = new MiniWpdb;
const SITE_NOW = '2026-12-23 08:39:29'; // データベースの時計とは違う固定の時刻
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-23' : SITE_NOW; }
function update_user_meta(...$a) {} function get_user_meta(...$a) { return ''; }
spl_autoload_register(function ($c) { if (str_starts_with($c, 'IMS\\')) { $p = IMS_SMOKE_ROOT . '/src/' . str_replace('\\', '/', substr($c, 4)) . '.php'; if (is_readable($p)) require $p; } });
use IMS\Module\Timecard\Repository as R; use IMS\Module\User\EmployeeRepository as E;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$U = 9931;
$clean = function () use ($wpdb, $U) {
  $wpdb->query("DELETE c FROM wp_attendance_corrections c JOIN wp_attendance_logs l ON l.log_id = c.log_id WHERE l.user_id = $U");
  foreach (['attendance_logs', 'salary_history', 'user_allowances'] as $tb) $wpdb->query("DELETE FROM wp_$tb WHERE user_id = $U");
};
$clean();
$at = fn(string $sql) => $wpdb->get_col($sql);
$id = R::insert_punch(['user_id' => $U, 'work_date' => '2026-12-22', 'punch_type' => 'clock_in', 'punched_at' => '2026-12-22 09:00:00']);
R::correct_punch($id, '2026-12-22 09:00:00', '2026-12-22 08:30:00', '修正', 1);
R::add_punch($U, '2026-12-22', 'clock_out', '2026-12-22 18:00:00', '追加', 1);
t('打刻・追加した打刻の登録日時', $at("SELECT created_at FROM wp_attendance_logs WHERE user_id = $U"), [SITE_NOW, SITE_NOW]);
t('修正・追加の修正日時', $at("SELECT c.corrected_at FROM wp_attendance_corrections c JOIN wp_attendance_logs l ON l.log_id = c.log_id WHERE l.user_id = $U"), [SITE_NOW, SITE_NOW]);
E::append_salary_history($U, 200000, '2026-12-01', '', 1);
t('基本給の登録日時', $at("SELECT created_at FROM wp_salary_history WHERE user_id = $U"), [SITE_NOW]);
E::append_allowance($U, 1, 5000, '2026-12-01', 1);
t('手当の登録日時', $at("SELECT created_at FROM wp_user_allowances WHERE user_id = $U"), [SITE_NOW]);
$clean();
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
