<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Timecard {
  final class Settings { public static $min = 30; public static function alert_threshold_min(): int { return self::$min; } }
}
namespace {
// 5n 残業申請ごとの退勤打刻のずれ（実DB。OvertimeDivergence）：最後の退勤・取り消した打刻は見ない・勤務日で探す・残業以外は含めない・しきい値は打刻設定
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
$wpdb = new MiniWpdb;
foreach (['Timecard/Schema', 'Approval/ApprovalTypeCatalog', 'Approval/OvertimeDivergenceCalculator', 'Approval/OvertimeDivergence'] as $c) require IMS_SMOKE_ROOT . "/src/Module/$c.php";
use IMS\Module\Approval\OvertimeDivergence as D;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$wpdb->query('DELETE FROM wp_attendance_logs');
$log = function (int $uid, string $date, string $type, string $at, bool $void = false) use ($wpdb): void {
  $wpdb->insert('wp_attendance_logs', ['user_id' => $uid, 'work_date' => $date, 'punch_type' => $type, 'punched_at' => $at, 'voided_at' => $void ? '2027-01-16 09:00:00' : null]);
};
$log(10, '2027-01-15', 'clock_in', '2027-01-15 09:00:00');
$log(10, '2027-01-15', 'clock_out', '2027-01-15 18:10:00');
$log(10, '2027-01-15', 'clock_out', '2027-01-15 19:32:00');
$log(10, '2027-01-15', 'clock_out', '2027-01-15 21:00:00', true); // 取り消した打刻
$log(11, '2027-01-15', 'clock_out', '2027-01-16 00:20:00');      // 日をまたいだ退勤（勤務日は 1/15）
$log(10, '2027-01-16', 'clock_out', '2027-01-16 18:00:00');

t('最後の退勤（取り消しは除く）', D::clock_outs([[10, '2027-01-15'], [11, '2027-01-15'], [10, '2027-01-15'], [12, '2027-01-15']]), ['10|2027-01-15' => '2027-01-15 19:32:00', '11|2027-01-15' => '2027-01-16 00:20:00']);
t('空なら問い合わせない', D::clock_outs([]), []);

$rows = [
  ['id' => 1, 'user_id' => 10, 'type_code' => 'overtime'],
  ['id' => 2, 'user_id' => 11, 'type_code' => 'overtime'],
  ['id' => 3, 'user_id' => 12, 'type_code' => 'overtime'],
  ['id' => 4, 'user_id' => 10, 'type_code' => 'paid_leave'],
  ['id' => 5, 'user_id' => 10, 'type_code' => 'overtime'],
];
$details = [
  1 => ['input' => ['target_date' => '2027-01-15', 'overtime_start_time' => '17:00', 'overtime_end_time' => '18:00']],
  2 => ['input' => ['target_date' => '2027-01-15', 'overtime_start_time' => '22:00', 'overtime_end_time' => '00:00']],
  3 => ['input' => ['target_date' => '2027-01-15', 'overtime_start_time' => '17:00', 'overtime_end_time' => '18:00']],
  4 => ['input' => ['target_date' => '2027-01-15']],
  5 => ['input' => ['target_date' => 'x']],
];
$r = D::for_rows($rows, $details);
t('残業だけ・日付が読めるものだけ', array_keys($r), [1, 2, 3]);
t('ずれあり（＋92分）', [$r[1]['diff'], $r[1]['divergent']], [92, true]);
t('日をまたぐ予定と退勤（＋20分）', [$r[2]['planned_end'], $r[2]['diff'], $r[2]['divergent']], ['2027-01-16 00:00:00', 20, false]);
t('退勤がまだ', [$r[3]['clock_out'], $r[3]['divergent']], [null, false]);
\IMS\Module\Timecard\Settings::$min = 15;
t('しきい値は打刻設定', [D::threshold(), D::for_rows($rows, $details)[2]['divergent']], [15, true]);
\IMS\Module\Timecard\Settings::$min = 0;
t('壊れたしきい値は30分', D::threshold(), 30);
$wpdb->query('DELETE FROM wp_attendance_logs');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
