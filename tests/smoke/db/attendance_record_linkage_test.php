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
}
namespace IMS\Support {
  final class UserRepository { public static function get_scheduled_work_hours(int $u): float { return 7.5; } }
}
namespace {
// 5k 遅刻・早退／残業の決裁完了で勤怠に記録（実DB。AttendanceRecordLinkage・ApprovalRepository::apply_decision・DailyAttendanceRepository::save_approval_fields）
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v, $o = 0) { return json_encode($v, $o); }
function do_action($hook, ...$a) { $GLOBALS['fired'][] = [$hook, ...$a]; }
function current_time($f) { return '2026-12-17 10:00:00'; }
$GLOBALS['fail_snapshot'] = false;
function apply_filters($hook, $value, ...$a) { return $hook === 'ims_approval_confirm_linkage' ? \IMS\Module\Approval\AttendanceRecordLinkage::filter_confirm_linkage($value, ...$a) : $value; }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class RecWpdb extends MiniWpdb {
  public $insert_id = 0;
  function insert($t, $d) { if ($GLOBALS['fail_snapshot'] && ($d['meta_key'] ?? '') === '_rollback_snapshot') return false; $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; }
}
$wpdb = new RecWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/LinkageFailure.php';
foreach (['Attendance/Schema', 'Attendance/AttendanceFlagCalculator', 'Attendance/DailyAttendanceRepository', 'Attendance/HolidayCalendar',
          'Approval/Schema', 'Approval/ApprovalTypeCatalog', 'Approval/ApprovalStateMachine', 'Approval/ApprovalFormDefinition', 'Approval/ApprovalRepository',
          'Approval/PaidLeaveCheck', 'Approval/AttendanceRecordCalculator', 'Approval/AttendanceRecordLinkage'] as $c) require IMS_SMOKE_ROOT . "/src/Module/$c.php";
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\AttendanceRecordLinkage as L;
use IMS\Module\Attendance\MonthlySummaryService as MS;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tables = ['wp_approval_types', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs', 'wp_daily_attendance'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'overtime', 'type_name' => '残業申請']); $ot = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'late_early', 'type_name' => '遅刻・早退申請']); $le = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'business_trip', 'type_name' => '出張申請']); $trip = $wpdb->insert_id;
$app = function (int $type, array $meta) use ($wpdb): int {
  $wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $type, 'status' => 'pending', 'current_step' => 1, 'total_steps' => 1]);
  $id = $wpdb->insert_id;
  foreach ($meta as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
  return $id;
};
$confirm = fn(int $id) => R::apply_decision($id, 1, 'confirmed', 1, 'final_approved', 30, null);
$day = fn(string $d) => $wpdb->get_row("SELECT overtime_approved, overtime_approved_minutes, note, scheduled_minutes, attendance_flag FROM wp_daily_attendance WHERE user_id = 10 AND work_date = '$d'");
$snap = fn(int $id) => json_decode((string) $wpdb->get_var("SELECT meta_value FROM wp_approval_meta WHERE approval_id = $id AND meta_key = '_rollback_snapshot'"), true);

// 残業：行が無い日は作る
$a = $app($ot, ['target_date' => '2026-12-21', 'overtime_start_time' => '18:00', 'overtime_end_time' => '20:00', 'reason' => '月末']);
t('残業：決裁できる', $confirm($a), true);
t('残業：行を作って承認を記録（所定時間も入れる）', $day('2026-12-21'), ['overtime_approved' => '1', 'overtime_approved_minutes' => '120', 'note' => null, 'scheduled_minutes' => '450', 'attendance_flag' => 'none']);
t('残業：元に戻す記録', [$snap($a)['existed'], $snap($a)['added_minutes'], $snap($a)['type']], [false, 120, 'overtime']);
// 同じ日にもう1件（日をまたぐ）→ 足す
$b = $app($ot, ['target_date' => '2026-12-21', 'overtime_start_time' => '23:00', 'overtime_end_time' => '00:30', 'reason' => '障害対応']);
$confirm($b);
t('残業：同じ日の2件目は時間を足す', $day('2026-12-21')['overtime_approved_minutes'], '210');
t('残業：2件目の記録は1件目のあとの値', [$snap($b)['existed'], $snap($b)['previous']['overtime_approved_minutes'], $snap($b)['added_minutes']], [true, 120, 90]);
// 既存の行（打刻済み）は労働時間を触らない
$wpdb->insert('wp_daily_attendance', ['user_id' => 10, 'work_date' => '2026-12-22', 'attendance_flag' => 'none', 'scheduled_minutes' => 480, 'actual_minutes' => 600, 'note' => '手書き']);
$c = $app($ot, ['target_date' => '2026-12-22', 'overtime_start_time' => '17:30', 'overtime_end_time' => '19:00', 'reason' => 'x']);
$confirm($c);
t('残業：既存の行は承認の列だけ書く', [$day('2026-12-22')['overtime_approved_minutes'], $day('2026-12-22')['scheduled_minutes'], $day('2026-12-22')['note'], (int) $wpdb->get_var("SELECT actual_minutes FROM wp_daily_attendance WHERE user_id = 10 AND work_date = '2026-12-22'")], ['90', '480', '手書き', 600]);

// 遅刻・早退
$d = $app($le, ['target_date' => '2026-12-22', 'late_early_type' => 'late', 'expected_time' => '10:00', 'reason' => '通院']);
t('遅刻：決裁できる', $confirm($d), true);
t('遅刻：メモに追記（元のメモは残す）', $day('2026-12-22')['note'], "手書き\n[申請番号{$d}] 遅刻（予定 10:00）");
t('遅刻：残業の記録はそのまま', $day('2026-12-22')['overtime_approved_minutes'], '90');
t('遅刻：元に戻す記録に元のメモ', [$snap($d)['previous']['note'], $snap($d)['type']], ['手書き', 'late_early']);
$e = $app($le, ['target_date' => '2026-12-23', 'late_early_type' => 'early', 'expected_time' => '15:00', 'reason' => '私用']);
$confirm($e);
t('早退：行が無い日は作る', [$day('2026-12-23')['note'], $day('2026-12-23')['overtime_approved']], ["[申請番号{$e}] 早退（予定 15:00）", '0']);

// 提出済みの月度
MS::$locked = ['10:2027-01'];
$g = $app($ot, ['target_date' => '2027-01-05', 'overtime_start_time' => '18:00', 'overtime_end_time' => '19:00', 'reason' => 'x']);
$err = $confirm($g);
t('提出済みの月度は決裁できない', [$err->get_error_code(), str_contains($err->get_error_message(), '2027年1月度の勤怠はすでに提出'), str_contains($err->get_error_message(), '差し戻して')], ['linkage_blocked', true, true]);
t('止めたら審査中のまま・行も作らない', [(string) R::find($g)['status'], $day('2027-01-05')], ['pending', null]);
$err = L::filter_approval_submit(null, 10, 'late_early', ['target_date' => '2027-01-06']);
t('提出済みの月度は申請もできない', [$err->get_error_code(), str_contains($err->get_error_data()['errors']['target_date'], '2027年1月度')], ['validation', true]);
t('提出済みでなければ申請できる', L::filter_approval_submit(null, 10, 'late_early', ['target_date' => '2027-02-06']), null);
t('残業・遅刻早退以外の申請は見ない', L::filter_approval_submit(null, 10, 'paid_leave', ['target_date' => '2027-01-06']), null);
t('承認待ち画面の注意', [count(L::review_notes(10, 'overtime', ['target_date' => '2027-01-05'])), L::review_notes(10, 'overtime', ['target_date' => '2027-02-05'])], [1, []]);
MS::$locked = [];

// 失敗したら全部戻す
$h = $app($ot, ['target_date' => '2027-02-10', 'overtime_start_time' => '18:00', 'overtime_end_time' => '19:00', 'reason' => 'x']);
$GLOBALS['fail_snapshot'] = true;
t('記録の保存に失敗すると linkage_failed', $confirm($h)->get_error_code(), 'linkage_failed');
$GLOBALS['fail_snapshot'] = false;
t('勤怠の書き込みも戻る', [$day('2027-02-10'), (string) R::find($h)['status']], [null, 'pending']);

// 壊れた入力・対象外
$i = $app($ot, ['target_date' => '2027-02-11', 'overtime_start_time' => '18:00', 'reason' => 'x']);
t('予定時刻が読めなければ決裁できない', [$confirm($i)->get_error_code(), $day('2027-02-11')], ['linkage_failed', null]);
$j = $app($trip, ['trip_start_date' => '2027-02-12']);
t('対象外の種類は何もしない', [$confirm($j), (string) R::find($j)['status']], [true, 'confirmed']);

foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
