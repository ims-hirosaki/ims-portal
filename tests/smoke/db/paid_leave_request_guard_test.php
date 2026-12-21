<?php
namespace IMS\Module\Approval { function error_log($m) { $GLOBALS['logged'][] = $m; return true; } }
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Attendance {
  final class SalaryCycleSettings { public static function year_month_for_date(string $d): string { return substr($d, 0, 7); } }
  final class MonthlySummaryService { public static function is_editable(int $u, string $ym): bool { return true; } }
  final class AttendanceFlagService {
    public static function set_flag(int $u, string $d, string $flag, ?int $min = null) {
      global $wpdb;
      $wpdb->query($wpdb->prepare('INSERT INTO wp_daily_attendance (user_id, work_date, attendance_flag, hourly_leave_minutes, scheduled_minutes) VALUES (%d, %s, %s, ' . ($min === null ? 'NULL' : (int) $min) . ', 480) ON DUPLICATE KEY UPDATE attendance_flag = VALUES(attendance_flag), hourly_leave_minutes = VALUES(hourly_leave_minutes)', $u, $d, $flag));
      return true;
    }
  }
}
namespace {
// 5z-9 有給休暇の申請と 09 の残日数・時間休の上限（実DB。05 PaidLeaveGuard → 09 PaidLeaveRequestService → フィルタ ims_paid_leave_pending → 05）
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v, $o = 0) { return json_encode($v, $o); }
function do_action($hook, ...$a) {}
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-21' : '2026-12-21 10:00:00'; }
$OPT = [];
function get_option($k, $d = false) { global $OPT; return $OPT[$k] ?? $d; }
function update_option($k, $v, $a = null) { global $OPT; $OPT[$k] = $v; return true; }
function get_user_meta($u, $k, $s = false) { return ''; }
function apply_filters($hook, $value, ...$a) {
  return match ($hook) {
    'ims_approval_confirm_linkage' => \IMS\Module\Approval\PaidLeaveGuard::filter_confirm_linkage($value, ...$a),
    'ims_paid_leave_pending'       => \IMS\Module\Approval\PaidLeaveGuard::filter_pending($value, ...$a),
    default                        => $value,
  };
}
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
$wpdb = new MiniWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/LinkageFailure.php';
foreach (['Attendance/Schema', 'Attendance/AttendanceFlagCalculator', 'Attendance/DailyAttendanceRepository', 'Attendance/HolidayCalendar', 'Attendance/HolidaySettings',
          'Approval/Schema', 'Approval/ApprovalTypeCatalog', 'Approval/ApprovalStateMachine', 'Approval/ApprovalRepository', 'Approval/PaidLeaveCheck', 'Approval/PaidLeaveTravelNoticeCalculator', 'Approval/PaidLeaveTravelNotice', 'Approval/PaidLeaveGuard',
          'PaidLeave/DateMath', 'PaidLeave/Schema', 'PaidLeave/PaidLeaveSettings', 'PaidLeave/GrantRepository', 'PaidLeave/LeaveUsage', 'PaidLeave/LeaveUsageRepository', 'PaidLeave/BalanceCalculator',
          'PaidLeave/HourlyAllowanceCalculator', 'PaidLeave/LeaveRequestCalculator', 'PaidLeave/PaidLeaveStatusService', 'PaidLeave/PaidLeaveRequestService'] as $c) require IMS_SMOKE_ROOT . "/src/Module/$c.php";
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\PaidLeaveGuard as G;
use IMS\Module\Attendance\HolidaySettings;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
foreach (['wp_approval_types', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs', 'wp_daily_attendance', 'wp_project_hours', 'wp_ims_paid_leave_grants'] as $tb) $wpdb->query("DELETE FROM $tb");
HolidaySettings::save_company(0, [6]);
$wpdb->insert('wp_approval_types', ['type_code' => 'paid_leave', 'type_name' => '有給休暇申請']); $type = $wpdb->insert_id;
$app = function (array $meta, string $status = 'pending') use ($wpdb, $type): int {
  $wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $type, 'status' => $status, 'current_step' => 1, 'total_steps' => 1]);
  $id = $wpdb->insert_id;
  foreach ($meta as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
  return $id;
};
$full   = fn($s, $e) => ['leave_type' => 'full', 'leave_start_date' => $s, 'leave_end_date' => $e];
$hourly = fn($d, $h) => ['leave_type' => 'hourly', 'leave_start_date' => $d, 'leave_end_date' => $d, 'leave_hours' => (string) $h];
$submit = fn(array $meta, ?int $id = null) => G::filter_approval_submit(null, 10, 'paid_leave', $meta, $id);

// 管理していない人（管理を始めた日が無い）には何もしない
t('管理前：止めない・注意も出さない', [$submit($hourly('2026-12-24', 50)), G::balance_warning(10, $full('2027-01-04', '2027-01-29'), 0, false), G::balance_overview(10, 0)], [null, null, null]);

update_option('ims_paid_leave_settings', ['grant_mode' => 'uniform', 'uniform_month' => 4, 'uniform_day' => 1, 'notice_after_months' => 9, 'start_date' => '2026-04-01']);
$wpdb->insert('wp_ims_paid_leave_grants', ['user_id' => 10, 'grant_type' => 'statutory', 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => '3.0', 'granted_hours' => 0, 'created_by' => 1, 'created_at' => '2026-04-01 00:00:00']);
$wpdb->insert('wp_daily_attendance', ['user_id' => 10, 'work_date' => '2026-06-01', 'attendance_flag' => 'hourly_leave', 'hourly_leave_minutes' => 1800, 'scheduled_minutes' => 480]); // 30時間

// 申請中の分（審査中・差し戻し）
$p1 = $app($full('2027-01-04', '2027-01-04'));
$p2 = $app($hourly('2026-12-22', 4), 'rejected');
$app($full('2027-02-01', '2027-02-01'), 'draft');
t('申請中の分（下書きは入れない・除く申請）', [count(G::filter_pending([], 10, 0)), count(G::filter_pending([], 10, $p1))], [2, 1]);
$o = G::balance_overview(10, 0);
t('申請できる残り：3日 − 30時間 − 申請中1日と4時間（=1.5日）', [$o['remaining'], $o['pending'], $o['available'], $o['hourly_remaining']], ['−6時間', '1.5日', '−2日と2時間', 6]);

// 時間休の上限：30時間使用・申請中4時間 → あと6時間
$e = $submit($hourly('2026-12-24', 7));
t('提出：上限を超える時間休は受け付けない', [is_wp_error($e), $e instanceof WP_Error ? $e->get_error_data()['errors']['leave_time_start'] : ''], [true, '時間休は1年で 40時間（5日分）までです。あと 6時間 取れます。']);
t('提出：上限の内ならよい', $submit($hourly('2026-12-24', 6)), null);
t('再提出：自分の申請中の分は数えない', $submit($hourly('2026-12-22', 10), $p2), null);
t('全日の申請は時間休の上限を見ない', $submit($full('2027-01-05', '2027-01-06')), null);

// 決裁：申請中のほかの分は数えない（決裁の時点で確かめ直す）
$h = $app($hourly('2026-12-24', 10));
t('決裁：申請中のほかの分は数えず、30 + 10 = 40 はちょうどよい', [R::apply_decision($h, 1, 'confirmed', 1, 'final_approved', 30, null), (string) R::find($h)['status']], [true, 'confirmed']);
$h2 = $app($hourly('2026-12-25', 1));
$r  = R::apply_decision($h2, 1, 'confirmed', 1, 'final_approved', 30, null);
t('決裁：上限を超えたら決裁させない', [$r instanceof WP_Error, (string) R::find($h2)['status'], str_contains($r instanceof WP_Error ? $r->get_error_message() : '', 'あと 0時間')], [true, 'pending', true]);
t('承認待ちの注意にも上限を出す', str_contains(implode(' ', G::review_notes(10, 'paid_leave', $hourly('2026-12-25', 1), $h2)), '時間休は1年で'), true);

// 5z-10 取得の一覧の申請番号（決裁済みだけ・日付ごと・管理を始めた日より前に終わったものは出さない）
$wpdb->insert('wp_approvals', ['user_id' => 11, 'approval_type_id' => $type, 'status' => 'confirmed', 'current_step' => 1, 'total_steps' => 1]); $o = $wpdb->insert_id;
foreach ($full('2027-01-04', '2027-01-05') as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $o, 'meta_key' => $k, 'meta_value' => $v]);
$old = $app($full('2026-03-30', '2026-03-31'), 'confirmed');
t('申請番号：社員ごと・日付ごと', G::filter_usage_refs([], [10, 11], '2026-04-01'), [10 => ['2026-12-24' => $h], 11 => ['2027-01-04' => $o, '2027-01-05' => $o]]);
t('申請番号：社員が空なら何もしない', G::filter_usage_refs([], [], '2026-04-01'), []);

// 残日数が足りない注意（止めない）
$w = G::balance_warning(10, $full('2027-01-05', '2027-01-06'), 0, false);
t('申請者向け：申請中の分も引いて足りない', [str_contains((string) $w, '足りません'), str_contains((string) $w, '申請後の残日数')], [true, true]);
$wa = G::balance_warning(10, $full('2027-01-04', '2027-01-04'), $p1, true);
t('承認者向け：決裁の時点の残日数', str_contains((string) $wa, '決裁すると、申請者の有給の残日数が'), true);
$wpdb->query("UPDATE wp_daily_attendance SET hourly_leave_minutes = 60 WHERE work_date = '2026-06-01'");
$wpdb->query("DELETE FROM wp_daily_attendance WHERE work_date = '2026-12-24'");
t('足りていれば注意しない', G::balance_warning(10, $full('2027-01-04', '2027-01-04'), $p1, true), null);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
