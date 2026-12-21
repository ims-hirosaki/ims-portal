<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5z-5 有給の一覧の読み出し（実DB）：複数の社員の付与・有給系の勤怠フラグの日をまとめて読む
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
mysqli_report(MYSQLI_REPORT_OFF);
require __DIR__ . '/miniwpdb.php'; $wpdb = new MiniWpdb;
require IMS_SMOKE_ROOT . '/src/Module/Attendance/Schema.php';
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/Schema.php';
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/GrantRepository.php';
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/LeaveUsageRepository.php';
use IMS\Module\PaidLeave\GrantRepository as G;
use IMS\Module\PaidLeave\LeaveUsageRepository as U;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$users = [7101, 7102, 7103];
$wpdb->query('DELETE FROM wp_ims_paid_leave_grants WHERE user_id IN (7101, 7102, 7103)');
$wpdb->query('DELETE FROM wp_daily_attendance WHERE user_id IN (7101, 7102, 7103)');

$ins = fn($u, $date, $days, $voided = 'NULL') => $wpdb->query("INSERT INTO wp_ims_paid_leave_grants (user_id, grant_type, grant_date, expires_on, granted_days, granted_hours, created_by, created_at, voided_at) VALUES ($u, 'statutory', '$date', DATE_ADD('$date', INTERVAL 2 YEAR), $days, 0, 1, '2027-01-01 00:00:00', $voided)");
$ins(7101, '2026-10-01', 11.0);
$ins(7101, '2025-10-01', 10.0);
$ins(7102, '2026-04-01', 10.0, "'2026-04-02 00:00:00'");
$g = G::for_users([7101, 7102, 7103, 7101]);
t('社員ごと・付与日の古い順', array_map(fn($r) => $r['grant_date'], $g[7101]), ['2025-10-01', '2026-10-01']);
t('取り消したものも返す（計算側で飛ばす）', [count($g[7102]), $g[7102][0]['voided_at']], [1, '2026-04-02 00:00:00']);
t('付与が無い社員は空', $g[7103], []);
t('指定が無ければ空', G::for_users([]), []);

$day = fn($u, $d, $flag, $min = 'NULL') => $wpdb->query("INSERT INTO wp_daily_attendance (user_id, work_date, attendance_flag, hourly_leave_minutes, scheduled_minutes) VALUES ($u, '$d', '$flag', $min, 480)");
$day(7101, '2026-03-31', 'paid_leave');
$day(7101, '2026-05-01', 'half_day_pm');
$day(7101, '2026-04-10', 'paid_leave');
$day(7101, '2026-04-11', 'work');
$day(7101, '2026-06-01', 'hourly_leave', 90);
$day(7102, '2026-07-01', 'half_day_am');
$r = U::rows_for_users($users, '2026-04-01');
t('有給系だけ・管理を始めた日から・日付の順', array_map(fn($x) => [$x['work_date'], $x['attendance_flag']], $r[7101]), [['2026-04-10', 'paid_leave'], ['2026-05-01', 'half_day_pm'], ['2026-06-01', 'hourly_leave']]);
t('時間休の分', (int) $r[7101][2]['hourly_leave_minutes'], 90);
t('別の社員', count($r[7102]), 1);
t('勤怠が無い社員は空', $r[7103], []);
t('管理を始めた日が空なら全部', count(U::rows_for_users([7101], '')[7101]), 4);

$wpdb->query('DELETE FROM wp_ims_paid_leave_grants WHERE user_id IN (7101, 7102, 7103)');
$wpdb->query('DELETE FROM wp_daily_attendance WHERE user_id IN (7101, 7102, 7103)');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
