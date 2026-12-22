<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static function can_manage_users(): bool { return false; } public static function can_approve(): bool { return false; } public static function can_run_closing(): bool { return false; } }
  final class UserRepository { public static function get_scheduled_work_hours(int $u): float { return 8.0; } public static function get_first_approver_id(int $u): ?int { return null; } public static function is_retired(int $u): bool { return false; } }
}
namespace IMS\Module\Attendance {
  final class AttendanceFlagLocks { public static function for_range(int $u, string $a, string $b): array { return []; } }
}
namespace {
// 5ab-11 対象期間が終わるまで提出できない（実DBの打刻から、提出処理まで。A53）
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
require __DIR__ . '/miniwpdb.php'; $wpdb = new \MiniWpdb;
class WP_Error { function __construct(public $c = '', public $m = '', public $d = null) {} function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } }
function is_wp_error($x) { return $x instanceof \WP_Error; }
$OPT = []; function get_option($k, $d = false) { global $OPT; return $OPT[$k] ?? $d; }
$NOW = ''; function current_time($f) { global $NOW; $ts = strtotime("$NOW UTC"); return $f === 'timestamp' ? $ts : gmdate($f === 'mysql' ? 'Y-m-d H:i:s' : $f, $ts); }
function apply_filters($n, $v, ...$a) { return $v; }
spl_autoload_register(function ($c) { if (str_starts_with($c, 'IMS\\')) { $p = IMS_SMOKE_ROOT . '/src/' . str_replace('\\', '/', substr($c, 4)) . '.php'; if (is_readable($p)) require $p; } });
use IMS\Module\Attendance\MonthlySummaryService as M;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
function submit(int $u, string $now, string $ym = '2026-12') { global $NOW; $NOW = $now; $r = M::submit($u, $u, $ym); return $r === true ? 'ok' : $r->get_error_code() . (str_contains($r->get_error_message(), '退勤していない') ? ':working' : ''); }
foreach (['monthly_summary', 'project_hours', 'daily_attendance', 'attendance_logs'] as $tb) $wpdb->query("DELETE FROM wp_$tb");
$punch = function (int $u, string $work, string $type, string $at) use ($wpdb) { $wpdb->insert('wp_attendance_logs', ['user_id' => $u, 'work_date' => $work, 'punch_type' => $type, 'punched_at' => $at]); };
// 事業別時間は別のチェックなので、打刻した日に割り当てておく
$alloc = function (int $u, string $d, string $a, string $b, int $m) use ($wpdb) { $wpdb->insert('wp_project_hours', ['user_id' => $u, 'work_date' => $d, 'business_id' => 1, 'start_time' => $a, 'end_time' => $b, 'minutes' => $m]); };

t('期間の途中は提出できない', submit(1, '2026-12-23 18:00:00'), 'period_not_ended');
t('提出の記録も作られない', M::current_status(1, '2026-12'), 'draft');
t('最終日・打刻なしは提出できない', submit(1, '2026-12-31 23:00:00'), 'period_not_ended');
$punch(1, '2026-12-31', 'clock_in', '2026-12-31 09:00:00');
t('最終日・勤務中は提出できない', submit(1, '2026-12-31 12:00:00'), 'period_not_ended');
$punch(1, '2026-12-31', 'clock_out', '2026-12-31 17:00:00'); $alloc(1, '2026-12-31', '09:00:00', '17:00:00', 480);
t('最終日・退勤後は当日に提出できる', submit(1, '2026-12-31 17:05:00'), 'ok');

t('最終日が休みなら翌日から提出できる', submit(2, '2027-01-01 00:01:00'), 'ok');

$punch(3, '2026-12-31', 'clock_in', '2026-12-31 22:00:00');
t('最終日からの夜勤が続いているあいだは提出できない', submit(3, '2027-01-01 01:00:00'), 'period_not_ended:working');
$punch(4, '2027-01-01', 'clock_in', '2027-01-01 22:00:00');
t('翌日の勤務中は、前の月の提出を止めない', submit(4, '2027-01-01 22:30:00'), 'ok');

$OPT['ims_salary_cycle_settings'] = ['closing_day' => 'day25', 'payment_day' => 'next25'];
t('25日締め：24日は提出できない', submit(5, '2026-12-24 20:00:00'), 'period_not_ended');
t('25日締め：26日は提出できる', submit(5, '2026-12-26 09:00:00'), 'ok');
$OPT['ims_salary_cycle_settings'] = ['closing_day' => 'next20', 'payment_day' => 'next25'];
t('翌月20日締め：期間は月末まで。31日は提出できず、1日から提出できる', [submit(6, '2026-12-31 09:00:00'), submit(6, '2027-01-01 09:00:00')], ['period_not_ended', 'ok']);

// 差し戻し後の再提出も同じ条件
$OPT = [];
$wpdb->insert('wp_monthly_summary', ['user_id' => 7, 'target_year_month' => '2026-12', 'status' => 'rejected_by_checker']);
t('差し戻し後の再提出も、期間が終わってから', [submit(7, '2026-12-23 18:00:00'), submit(7, '2027-01-01 09:00:00')], ['period_not_ended', 'ok']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
