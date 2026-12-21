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
  final class MonthlySummaryService {
    public static array $locked = [];
    public static function is_editable(int $u, string $ym): bool { return !in_array("$u:$ym", self::$locked, true); }
  }
  // 本物の set_flag / restore_flag の代わり：フラグを書き、有給なら自動割り当ての行を足し、外せば消す。
  final class AttendanceFlagService {
    public static array $restored = [];
    public static ?string $fail_on = null;
    private static function write(int $u, string $d, string $flag, ?int $min): void {
      global $wpdb;
      $wpdb->query($wpdb->prepare('INSERT INTO wp_daily_attendance (user_id, work_date, attendance_flag, hourly_leave_minutes, scheduled_minutes) VALUES (%d, %s, %s, ' . ($min === null ? 'NULL' : (int) $min) . ', 480) ON DUPLICATE KEY UPDATE attendance_flag = VALUES(attendance_flag), hourly_leave_minutes = VALUES(hourly_leave_minutes)', $u, $d, $flag));
      if ($flag === 'paid_leave') {
        $wpdb->insert('wp_project_hours', ['user_id' => $u, 'work_date' => $d, 'business_id' => 1, 'start_time' => '08:30:00', 'end_time' => '16:30:00', 'minutes' => 480, 'is_auto_assigned' => 1]);
      } else {
        $wpdb->query($wpdb->prepare('DELETE FROM wp_project_hours WHERE user_id = %d AND work_date = %s AND is_auto_assigned = 1', $u, $d));
      }
    }
    public static function set_flag(int $u, string $d, string $flag, ?int $min = null) { self::write($u, $d, $flag, $min); return true; }
    public static function restore_flag(int $u, string $d, string $flag, ?int $min = null) {
      if ($d === self::$fail_on) { self::write($u, $d, $flag, $min); return new \WP_Error('db_error', '勤怠フラグの保存に失敗しました。'); }
      self::$restored[] = [$d, $flag, $min];
      self::write($u, $d, $flag, $min);
      return true;
    }
  }
}
namespace IMS\Support {
  final class UserRepository { public static function get_scheduled_work_hours(int $u): float { return 7.5; } }
}
namespace {
// 5l-2 管理者取消と勤怠の巻き戻し（実DB。ApprovalRepository::apply_cancel・PaidLeaveGuard / AttendanceRecordLinkage の取消フィルタ）
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v, $o = 0) { return json_encode($v, $o); }
function do_action($hook, ...$a) { $GLOBALS['fired'][] = [$hook, ...$a]; }
function current_time($f) { return '2026-12-17 10:00:00'; }
$OPT = [];
function get_option($k, $d = false) { global $OPT; return $OPT[$k] ?? $d; }
function update_option($k, $v, $a = null) { global $OPT; $OPT[$k] = $v; return true; }
function get_user_meta($u, $k, $s = false) { return ''; }
$GLOBALS['extra_fail'] = false;
function apply_filters($hook, $value, ...$a) {
  if ($hook === 'ims_approval_confirm_linkage') {
    $value = \IMS\Module\Approval\PaidLeaveGuard::filter_confirm_linkage($value, ...$a);
    return \IMS\Module\Approval\AttendanceRecordLinkage::filter_confirm_linkage($value, ...$a);
  }
  if ($hook === 'ims_approval_cancel_linkage') {
    $value = \IMS\Module\Approval\PaidLeaveGuard::filter_cancel_linkage($value, ...$a);
    $value = \IMS\Module\Approval\AttendanceRecordLinkage::filter_cancel_linkage($value, ...$a);
    return $GLOBALS['extra_fail'] ? false : $value; // 他の受け口が失敗した場合
  }
  return $value;
}
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class CancelWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new CancelWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/LinkageFailure.php';
foreach (['Attendance/Schema', 'Attendance/AttendanceFlagCalculator', 'Attendance/DailyAttendanceRepository', 'Attendance/HolidayCalendar', 'Attendance/HolidaySettings',
          'Approval/Schema', 'Approval/ApprovalTypeCatalog', 'Approval/ApprovalStateMachine', 'Approval/ApprovalFormDefinition', 'Approval/ApprovalRepository',
          'Approval/PaidLeaveCheck', 'Approval/PaidLeaveTravelNoticeCalculator', 'Approval/PaidLeaveTravelNotice', 'Approval/PaidLeaveGuard', 'Approval/AttendanceRecordCalculator', 'Approval/AttendanceRecordLinkage'] as $c) require IMS_SMOKE_ROOT . "/src/Module/$c.php";
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Attendance\AttendanceFlagService as AFS;
use IMS\Module\Attendance\HolidaySettings;
use IMS\Module\Attendance\MonthlySummaryService as MS;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tables = ['wp_approval_types', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs', 'wp_daily_attendance', 'wp_project_hours'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'paid_leave', 'type_name' => '有給休暇申請']); $lv = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'overtime', 'type_name' => '残業申請']); $ot = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'late_early', 'type_name' => '遅刻・早退申請']); $le = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'business_trip', 'type_name' => '出張申請']); $trip = $wpdb->insert_id;
HolidaySettings::save_company(0, [6]);
$app = function (int $type, array $meta) use ($wpdb): int {
  $wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $type, 'status' => 'pending', 'current_step' => 1, 'total_steps' => 1]);
  $id = $wpdb->insert_id;
  foreach ($meta as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
  return $id;
};
$confirm = fn(int $id) => R::apply_decision($id, 1, 'confirmed', 1, 'final_approved', 30, null);
$cancel  = fn(int $id) => R::apply_cancel($id, 5, '二重申請のため');
$row     = fn(int $id) => R::find($id);
$flags   = fn() => \IMS\Module\Attendance\DailyAttendanceRepository::flags_in_range(10, '2027-01-01', '2027-12-31');
$hours   = fn() => (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_project_hours');
$day     = fn(string $d) => $wpdb->get_row("SELECT overtime_approved, overtime_approved_minutes, note FROM wp_daily_attendance WHERE user_id = 10 AND work_date = '$d'");
$logs    = fn(int $id) => $wpdb->get_col("SELECT action FROM wp_approval_logs WHERE approval_id = $id ORDER BY id");

// 有給（全日）：行が無かった日と、もとから行があった日
$wpdb->insert('wp_daily_attendance', ['user_id' => 10, 'work_date' => '2027-02-11', 'attendance_flag' => 'none', 'scheduled_minutes' => 480]);
$a = $app($lv, ['leave_type' => 'full', 'leave_start_date' => '2027-02-10', 'leave_end_date' => '2027-02-11']);
t('前提：有給を決裁', [$confirm($a), $flags(), $hours()], [true, ['2027-02-10' => 'paid_leave', '2027-02-11' => 'paid_leave'], 2]);

// 提出済みの月度は取り消せない
MS::$locked = ['10:2027-02'];
$e = $cancel($a);
t('提出済み：取り消せない', [$e->get_error_code(), str_contains($e->get_error_message(), '2027年2月度の勤怠はすでに提出'), str_contains($e->get_error_message(), 'この申請は取り消せません。')], ['linkage_blocked', true, true]);
t('提出済み：決裁完了のまま・ログも無い・勤怠もそのまま', [(string) $row($a)['status'], $logs($a), $flags()['2027-02-10']], ['confirmed', ['final_approved'], 'paid_leave']);
MS::$locked = [];

// 決裁のあとで書き換えた日があれば取り消せない
$wpdb->query("UPDATE wp_daily_attendance SET attendance_flag = 'holiday_work' WHERE user_id = 10 AND work_date = '2027-02-11'");
$e = $cancel($a);
t('書き換えあり：取り消せない（日付を出す）', [$e->get_error_code(), str_contains($e->get_error_message(), '2月11日（木） 今は')], ['linkage_blocked', true]);
t('書き換えあり：何も戻さない', [(string) $row($a)['status'], AFS::$restored, $flags()['2027-02-10']], ['confirmed', [], 'paid_leave']);
$wpdb->query("UPDATE wp_daily_attendance SET attendance_flag = 'paid_leave' WHERE user_id = 10 AND work_date = '2027-02-11'");

// 途中で失敗したら全部戻す
AFS::$fail_on = '2027-02-11';
$e = $cancel($a);
t('戻す途中で失敗：linkage_failed', [$e->get_error_code(), str_contains($e->get_error_message(), '取消はしていません')], ['linkage_failed', true]);
t('戻す途中で失敗：1日目も戻らない（トランザクション）', [(string) $row($a)['status'], $flags(), $hours(), $logs($a)], ['confirmed', ['2027-02-10' => 'paid_leave', '2027-02-11' => 'paid_leave'], 2, ['final_approved']]);
$fail = json_decode((string) $wpdb->get_var("SELECT meta_value FROM wp_approval_meta WHERE approval_id = $a AND meta_key = '_linkage_failure' ORDER BY id DESC LIMIT 1"), true);
t('A21：取消の巻き戻しの失敗も記録に残す', [$fail['operation'] ?? null, $fail['code'] ?? null], ['cancel', 'linkage_failed']);
t('A21：お知らせ（ims_approval_linkage_failed）を出す', end($GLOBALS['fired'])[0] ?? null, 'ims_approval_linkage_failed');
AFS::$fail_on = null; AFS::$restored = [];

// 他の受け口が失敗しても全部戻す
$GLOBALS['extra_fail'] = true;
t('他の受け口の失敗：linkage_failed', $cancel($a)->get_error_code(), 'linkage_failed');
t('他の受け口の失敗：何も変わらない', [(string) $row($a)['status'], $flags()['2027-02-10'], $hours()], ['confirmed', 'paid_leave', 2]);
$GLOBALS['extra_fail'] = false; AFS::$restored = [];

// 取り消せる
t('有給：取り消せる', $cancel($a), true);
$r = $row($a);
t('有給：管理者取消・日時と取り消した人', [(string) $r['status'], (string) $r['cancelled_at'], (int) $r['cancelled_by']], ['cancelled', '2026-12-17 10:00:00', 5]);
t('有給：ログに理由つきで残る', [$logs($a), $wpdb->get_var("SELECT comment FROM wp_approval_logs WHERE approval_id = $a AND action = 'cancelled'")], [['final_approved', 'cancelled'], '二重申請のため']);
t('有給：フラグを決裁前に戻す', [AFS::$restored, $flags()], [[['2027-02-10', 'none', null], ['2027-02-11', 'none', null]], ['2027-02-10' => 'none', '2027-02-11' => 'none']]);
t('有給：自動割り当ての行も消える', $hours(), 0);
t('有給：2回目は取り消せない', $cancel($a)->get_error_code(), 'invalid_status');

// 時間休：分が変わっていれば止める
$h = $app($lv, ['leave_type' => 'hourly', 'leave_start_date' => '2027-02-16', 'leave_end_date' => '2027-02-16', 'leave_time_start' => '09:00', 'leave_time_end' => '10:30', 'leave_hours' => '1.5']);
$confirm($h);
$wpdb->query("UPDATE wp_daily_attendance SET hourly_leave_minutes = 60 WHERE user_id = 10 AND work_date = '2027-02-16'");
t('時間休：分が変わっていれば取り消せない', $cancel($h)->get_error_code(), 'linkage_blocked');
$wpdb->query("UPDATE wp_daily_attendance SET hourly_leave_minutes = 90 WHERE user_id = 10 AND work_date = '2027-02-16'");
t('時間休：同じなら取り消せる', [$cancel($h), $flags()['2027-02-16']], [true, 'none']);

// 残業：2件を足した日から、自分の分だけ引く
$o1 = $app($ot, ['target_date' => '2027-03-22', 'overtime_start_time' => '18:00', 'overtime_end_time' => '20:00', 'reason' => 'x']);
$o2 = $app($ot, ['target_date' => '2027-03-22', 'overtime_start_time' => '20:00', 'overtime_end_time' => '22:30', 'reason' => 'y']);
$confirm($o1); $confirm($o2);
t('前提：残業の合計', $day('2027-03-22')['overtime_approved_minutes'], '270');
t('残業：2件目を取り消すと 120 分', [$cancel($o2), $day('2027-03-22')], [true, ['overtime_approved' => '1', 'overtime_approved_minutes' => '120', 'note' => null]]);
t('残業：1件目も取り消すと承認なし', [$cancel($o1), $day('2027-03-22')], [true, ['overtime_approved' => '0', 'overtime_approved_minutes' => null, 'note' => null]]);
$o3 = $app($ot, ['target_date' => '2027-03-24', 'overtime_start_time' => '18:00', 'overtime_end_time' => '20:00', 'reason' => 'z']);
$confirm($o3);
$wpdb->query("UPDATE wp_daily_attendance SET overtime_approved_minutes = 60 WHERE user_id = 10 AND work_date = '2027-03-24'");
$e = $cancel($o3);
t('残業：記録が減っていれば取り消せない', [$e->get_error_code(), str_contains($e->get_error_message(), '3月24日（水） の残業の記録が書き換えられています'), (string) $row($o3)['status']], ['linkage_blocked', true, 'confirmed']);
MS::$locked = ['10:2027-03'];
$wpdb->query("UPDATE wp_daily_attendance SET overtime_approved_minutes = 120 WHERE user_id = 10 AND work_date = '2027-03-24'");
t('残業：提出済みの月度は取り消せない', [$cancel($o3)->get_error_code(), $day('2027-03-24')['overtime_approved_minutes']], ['linkage_blocked', '120']);
MS::$locked = [];

// 遅刻：メモから自分の行だけ消す
$wpdb->insert('wp_daily_attendance', ['user_id' => 10, 'work_date' => '2027-03-23', 'attendance_flag' => 'none', 'scheduled_minutes' => 450, 'note' => '手書き']);
$l1 = $app($le, ['target_date' => '2027-03-23', 'late_early_type' => 'late', 'expected_time' => '10:00', 'reason' => '通院']);
$confirm($l1);
$wpdb->query("UPDATE wp_daily_attendance SET note = CONCAT(note, '\n追記') WHERE user_id = 10 AND work_date = '2027-03-23'");
t('遅刻：取り消せる（あとの追記は残す）', [$cancel($l1), $day('2027-03-23')['note']], [true, "手書き\n追記"]);

// 勤怠に反映していない申請（5j より前・対象外の種類）は状態だけ変える
$wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $lv, 'status' => 'confirmed', 'current_step' => 1, 'total_steps' => 1]); $old = $wpdb->insert_id;
$wpdb->insert('wp_approval_meta', ['approval_id' => $old, 'meta_key' => 'leave_start_date', 'meta_value' => '2026-11-02']);
AFS::$restored = [];
t('記録の無い申請：状態だけ取り消し', [$cancel($old), (string) $row($old)['status'], AFS::$restored], [true, 'cancelled', []]);
$tp = $app($trip, ['trip_start_date' => '2027-04-01']);
$confirm($tp);
t('対象外の種類：取り消せる', [$cancel($tp), (string) $row($tp)['status']], [true, 'cancelled']);

// 決裁完了でなければ取り消せない
$p = $app($ot, ['target_date' => '2027-04-05', 'overtime_start_time' => '18:00', 'overtime_end_time' => '19:00', 'reason' => 'x']);
t('審査中は取り消せない', [$cancel($p)->get_error_code(), (string) $row($p)['status']], ['invalid_status', 'pending']);
t('無い申請', $cancel(999999)->get_error_code(), 'invalid_status');

foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
