<?php
namespace IMS\Module\Approval { function error_log($m) { $GLOBALS['logged'][] = $m; return true; } }
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Attendance {
  use IMS\Support\DbTransaction;
  final class SalaryCycleSettings {
    public static function year_month_for_date(string $d): string { return substr($d, 0, 7); }
  }
  final class MonthlySummaryService {
    public static array $locked = [];
    public static function is_editable(int $u, string $ym): bool { return !in_array("$u:$ym", self::$locked, true); }
  }
  // 本物の set_flag の代わり：行を書き、事業別時間の自動割り当て（中で自前のトランザクションを張る）をまねる。
  final class AttendanceFlagService {
    public static array $calls = [];
    public static ?string $fail_on = null;        // この日は WP_Error を返す
    public static ?string $inner_fail_on = null;  // この日は内側のトランザクションが失敗する（set_flag は true を返す）
    public static function set_flag(int $u, string $d, string $flag, ?int $min = null) {
      global $wpdb;
      self::$calls[] = [$d, $flag, $min];
      if ($d === self::$fail_on) return new \WP_Error('month_locked', 'この月度はすでに提出されているため、編集できません。');
      $wpdb->query($wpdb->prepare('INSERT INTO wp_daily_attendance (user_id, work_date, attendance_flag, hourly_leave_minutes, scheduled_minutes) VALUES (%d, %s, %s, ' . ($min === null ? 'NULL' : (int) $min) . ', 480) ON DUPLICATE KEY UPDATE attendance_flag = VALUES(attendance_flag), hourly_leave_minutes = VALUES(hourly_leave_minutes)', $u, $d, $flag));
      DbTransaction::begin();
      $wpdb->insert('wp_project_hours', ['user_id' => $u, 'work_date' => $d, 'business_id' => 1, 'start_time' => '08:30:00', 'end_time' => '16:30:00', 'minutes' => 480, 'is_auto_assigned' => 1]);
      if ($d === self::$inner_fail_on) { DbTransaction::rollback(); return true; }
      DbTransaction::commit();
      return true;
    }
  }
}
namespace {
// 5j-3 有給の決裁完了で勤怠に反映（実DB。PaidLeaveGuard::filter_confirm_linkage・ApprovalRepository::apply_decision・DbTransaction）
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v, $o = 0) { return json_encode($v, $o); }
function do_action($hook, ...$a) { $GLOBALS['fired'][] = [$hook, ...$a]; }
function current_time($f) { return '2026-12-17 10:00:00'; }
$OPT = [];
function get_option($k, $d = false) { global $OPT; return $OPT[$k] ?? $d; }
function update_option($k, $v, $a = null) { global $OPT; $OPT[$k] = $v; return true; }
function get_user_meta($u, $k, $s = false) { return ''; }
function apply_filters($hook, $value, ...$a) { return $hook === 'ims_approval_confirm_linkage' ? \IMS\Module\Approval\PaidLeaveGuard::filter_confirm_linkage($value, ...$a) : $value; }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class LinkWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new LinkWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/LinkageFailure.php';
foreach (['Attendance/Schema', 'Attendance/AttendanceFlagCalculator', 'Attendance/DailyAttendanceRepository', 'Attendance/HolidayCalendar', 'Attendance/HolidaySettings',
          'Approval/Schema', 'Approval/ApprovalTypeCatalog', 'Approval/ApprovalStateMachine', 'Approval/ApprovalRepository', 'Approval/PaidLeaveCheck', 'Approval/PaidLeaveTravelNoticeCalculator', 'Approval/PaidLeaveTravelNotice', 'Approval/PaidLeaveGuard'] as $c) require IMS_SMOKE_ROOT . "/src/Module/$c.php";
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Attendance\AttendanceFlagService as AFS;
use IMS\Module\Attendance\HolidaySettings;
use IMS\Module\Attendance\MonthlySummaryService as MS;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tables = ['wp_approval_types', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs', 'wp_daily_attendance', 'wp_project_hours'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'paid_leave', 'type_name' => '有給休暇申請']); $leave_type = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'overtime', 'type_name' => '残業申請']); $ot_type = $wpdb->insert_id;
$app = function (int $type, array $meta) use ($wpdb): int {
  $wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $type, 'status' => 'pending', 'current_step' => 2, 'total_steps' => 2]);
  $id = $wpdb->insert_id;
  foreach ($meta as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
  return $id;
};
$confirm = fn(int $id) => R::apply_decision($id, 2, 'confirmed', 2, 'final_approved', 30, null);
$status  = fn(int $id) => (string) R::find($id)['status'];
$flags   = fn() => \IMS\Module\Attendance\DailyAttendanceRepository::flags_in_range(10, '2026-01-01', '2027-12-31');
$hours   = fn() => (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_project_hours');
$snap    = fn(int $id) => json_decode((string) $wpdb->get_var("SELECT meta_value FROM wp_approval_meta WHERE approval_id = $id AND meta_key = '_rollback_snapshot'"), true);
HolidaySettings::save_company(0, [6]); // 法定=日・所定=土

// 全日：所定休日（土）も含めて期間の全日を有給に
$wpdb->insert('wp_daily_attendance', ['user_id' => 10, 'work_date' => '2026-12-24', 'attendance_flag' => 'none', 'scheduled_minutes' => 480]);
$id = $app($leave_type, ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-26']);
t('全日：決裁できる', $confirm($id), true);
t('全日：決裁完了', $status($id), 'confirmed');
t('全日：期間の全日が有給（所定休日の土曜も）', $flags(), ['2026-12-24' => 'paid_leave', '2026-12-25' => 'paid_leave', '2026-12-26' => 'paid_leave']);
t('全日：元に戻す記録（元の行の有無とフラグ）', array_map(fn($d) => [$d['date'], $d['existed'], $d['flag']], $snap($id)['days']), [['2026-12-24', true, 'none'], ['2026-12-25', false, 'none'], ['2026-12-26', false, 'none']]);
t('全日：記録の種類', [$snap($id)['type'], $snap($id)['applied_flag']], ['paid_leave', 'paid_leave']);

// 半日・時間休
AFS::$calls = [];
$id = $app($leave_type, ['leave_type' => 'half_am', 'leave_start_date' => '2026-12-28', 'leave_end_date' => '2026-12-28']);
$confirm($id);
$id2 = $app($leave_type, ['leave_type' => 'hourly', 'leave_start_date' => '2026-12-29', 'leave_end_date' => '2026-12-29', 'leave_time_start' => '09:00', 'leave_time_end' => '10:30', 'leave_hours' => '1.5']);
$confirm($id2);
t('半日（午前）と時間休（90分）', AFS::$calls, [['2026-12-28', 'half_day_am', null], ['2026-12-29', 'hourly_leave', 90]]);
t('時間休の記録に分', $snap($id2)['applied_minutes'], 90);

// 止める：別の勤怠フラグ
$wpdb->insert('wp_daily_attendance', ['user_id' => 10, 'work_date' => '2027-01-05', 'attendance_flag' => 'holiday_work', 'scheduled_minutes' => 480]);
$id = $app($leave_type, ['leave_type' => 'full', 'leave_start_date' => '2027-01-04', 'leave_end_date' => '2027-01-05']);
$before = [$flags(), $hours()]; AFS::$calls = [];
$e = $confirm($id);
t('別のフラグがあれば決裁できない', [$e->get_error_code(), str_contains($e->get_error_message(), '1月5日（火） 休日出勤'), str_contains($e->get_error_message(), '差し戻して')], ['linkage_blocked', true, true]);
t('審査中・最終ステップのまま', [$status($id), (int) R::find($id)['current_step']], ['pending', 2]);
t('勤怠は書き換えない', [[$flags(), $hours()], AFS::$calls], [$before, []]);
t('決裁のログも残らない', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_approval_logs WHERE approval_id = $id"), 0);

// 止める：法定休日・提出済みの月度
$id = $app($leave_type, ['leave_type' => 'full', 'leave_start_date' => '2027-01-08', 'leave_end_date' => '2027-01-11']);
MS::$locked = ['10:2027-01'];
$e = $confirm($id);
t('法定休日と提出済みの月度をまとめて出す', [$e->get_error_code(), str_contains($e->get_error_message(), '1月10日（日）は法定休日'), str_contains($e->get_error_message(), '2027年1月度の勤怠はすでに提出')], ['linkage_blocked', true, true]);
MS::$locked = [];
t('止めたら審査中のまま', $status($id), 'pending');

// 途中で失敗したら全部戻す（set_flag がエラー）
$id = $app($leave_type, ['leave_type' => 'full', 'leave_start_date' => '2027-02-01', 'leave_end_date' => '2027-02-03']);
$before = [$flags(), $hours()];
AFS::$fail_on = '2027-02-02';
$e = $confirm($id);
AFS::$fail_on = null;
t('2日目で失敗すると linkage_failed', [$e->get_error_code(), str_contains($e->get_error_message(), '2月2日（火）の勤怠に反映できませんでした')], ['linkage_failed', true]);
t('1日目の書き換えも残らない', [$flags(), $hours()], $before);
t('審査中のまま・記録も残らない', [$status($id), $snap($id)], ['pending', null]);

// 内側（事業別時間の自動割り当て）のトランザクションが失敗しても全部戻す
AFS::$inner_fail_on = '2027-02-03';
$e = $confirm($id);
AFS::$inner_fail_on = null;
t('内側の失敗でも linkage_failed', $e->get_error_code(), 'linkage_failed');
t('内側の失敗でも全部戻る', [$flags(), $hours(), $status($id), $snap($id)], [$before[0], $before[1], 'pending', null]);
t('失敗のあとはトランザクションの外', \IMS\Support\DbTransaction::in_progress(), false);
t('もう一度決裁すれば反映できる', [$confirm($id), $status($id)], [true, 'confirmed']);

// 有給以外・壊れた入力
$id = $app($ot_type, ['target_date' => '2027-03-01']);
t('有給以外は何もしない', [$confirm($id), $status($id)], [true, 'confirmed']);
$id = $app($leave_type, ['leave_type' => 'full']);
t('期間が読めなければ決裁できない', [$confirm($id)->get_error_code(), $status($id)], ['linkage_failed', 'pending']);

foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
