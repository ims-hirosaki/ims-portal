<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Attendance {
  // 締め日は末日。提出済みの月度は $locked に入れる。
  final class SalaryCycleSettings {
    public static function period_for_year_month(string $ym): array { $s = $ym . '-01'; return ['start' => $s, 'end' => date('Y-m-t', strtotime($s)), 'deadline' => '']; }
    public static function year_month_for_date(string $d): string { return substr($d, 0, 7); }
  }
  final class MonthlySummaryService {
    public static array $locked = [];
    public static function is_editable(int $u, string $ym): bool { return !in_array("$u:$ym", self::$locked, true); }
  }
}
namespace {
// 5j-2 有給と勤怠の食い違いの防止（実DB。PaidLeaveGuard・ApprovalRepository::open_attendance_applications_for_user・DailyAttendanceRepository::flags_in_range）
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
$OPT = [];
function get_option($k, $d = false) { global $OPT; return $OPT[$k] ?? $d; }
function update_option($k, $v, $a = null) { global $OPT; $OPT[$k] = $v; return true; }
function get_user_meta($u, $k, $s = false) { return ''; }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
$wpdb = new MiniWpdb;
foreach (['Attendance/Schema', 'Attendance/AttendanceFlagCalculator', 'Attendance/DailyAttendanceRepository', 'Attendance/HolidayCalendar', 'Attendance/HolidaySettings',
          'Approval/Schema', 'Approval/ApprovalTypeCatalog', 'Approval/ApprovalStateMachine', 'Approval/ApprovalRepository', 'Approval/PaidLeaveCheck', 'Approval/PaidLeaveGuard'] as $c) require IMS_SMOKE_ROOT . "/src/Module/$c.php";
use IMS\Module\Approval\PaidLeaveGuard as G;
use IMS\Module\Attendance\HolidaySettings;
use IMS\Module\Attendance\MonthlySummaryService as MS;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
foreach (['wp_approval_types', 'wp_approvals', 'wp_approval_meta', 'wp_daily_attendance'] as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'paid_leave', 'type_name' => '有給休暇申請']);
$leave_type = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');
$wpdb->insert('wp_approval_types', ['type_code' => 'overtime', 'type_name' => '残業申請']);
$ot_type = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');
$wpdb->insert('wp_approval_types', ['type_code' => 'late_early', 'type_name' => '遅刻・早退申請']);
$le_type = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');
$wpdb->insert('wp_approval_types', ['type_code' => 'business_trip', 'type_name' => '出張申請']);
$trip_type = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');
$app = function (int $user, int $type, string $status, array $meta) use ($wpdb): int {
  $wpdb->insert('wp_approvals', ['user_id' => $user, 'approval_type_id' => $type, 'status' => $status]);
  $id = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');
  foreach ($meta as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
  return $id;
};
HolidaySettings::save_company(0, [6]); // 法定=日・所定=土
$leave = ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-26'];

// ── 05 の提出 ──
t('平日〜所定休日（土）は提出できる', G::filter_approval_submit(null, 10, 'paid_leave', $leave), null);
$e = G::filter_approval_submit(null, 10, 'paid_leave', ['leave_start_date' => '2026-12-25', 'leave_end_date' => '2026-12-28']);
t('法定休日（日）を含むと提出できない', [$e->get_error_code(), str_contains($e->get_error_data()['errors']['leave_start_date'], '12月27日（日）は法定休日')], ['validation', true]);
t('有給以外の申請は見ない', G::filter_approval_submit(null, 10, 'overtime', ['leave_start_date' => '2026-12-27', 'leave_end_date' => '2026-12-27']), null);
$prev = new WP_Error('x', 'prev');
t('先のチェックのエラーはそのまま', G::filter_approval_submit($prev, 10, 'paid_leave', $leave), $prev);
MS::$locked = ['10:2026-12'];
$e = G::filter_approval_submit(null, 10, 'paid_leave', $leave);
t('勤怠を提出済みの月度は提出できない', str_contains($e->get_error_data()['errors']['leave_start_date'], '2026年12月度の勤怠はすでに提出'), true);
t('月またぎは提出済みの月度だけ出す', str_contains(G::filter_approval_submit(null, 10, 'paid_leave', ['leave_start_date' => '2026-12-31', 'leave_end_date' => '2027-01-01'])->get_error_data()['errors']['leave_start_date'], '2026年12月度の勤怠'), true);
t('他の社員の提出済みは関係ない', G::filter_approval_submit(null, 11, 'paid_leave', $leave), null);
MS::$locked = [];
HolidaySettings::save_company(null, []);
t('法定休日を設定していなければ日曜も提出できる', G::filter_approval_submit(null, 10, 'paid_leave', ['leave_start_date' => '2026-12-27', 'leave_end_date' => '2026-12-27']), null);
HolidaySettings::save_company(0, [6]);

// ── 03 の勤怠提出 ──
t('承認待ちの有給が無ければ提出できる', G::filter_monthly_submit(null, 10, '2026-12'), null);
$p  = $app(10, $leave_type, 'pending', ['leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25']);
$r  = $app(10, $leave_type, 'rejected', ['leave_start_date' => '2027-01-05', 'leave_end_date' => '2027-01-05']);
$app(10, $leave_type, 'confirmed', ['leave_start_date' => '2026-11-10', 'leave_end_date' => '2026-11-10']);
$app(10, $leave_type, 'draft', ['leave_start_date' => '2026-11-11', 'leave_end_date' => '2026-11-11']);
$app(10, $leave_type, 'withdrawn', ['leave_start_date' => '2026-11-12', 'leave_end_date' => '2026-11-12']);
$app(10, $trip_type, 'pending', ['trip_start_date' => '2026-11-13', 'trip_end_date' => '2026-11-13']);
$app(11, $leave_type, 'pending', ['leave_start_date' => '2026-11-14', 'leave_end_date' => '2026-11-14']);
$ot = $app(10, $ot_type, 'pending', ['target_date' => '2027-02-03']);
$le = $app(10, $le_type, 'rejected', ['target_date' => '2027-03-04']);
$open = \IMS\Module\Approval\ApprovalRepository::open_attendance_applications_for_user(10);
t('決裁前の申請を読む（有給・残業・遅刻早退／審査中・差し戻し／本人のみ）', array_map('intval', array_column($open, 'id')), [$p, $r, $ot, $le]);
t('残業・遅刻早退は対象日を期間にする', [$open[2]['start_date'], $open[2]['end_date'], $open[3]['type_name']], ['2027-02-03', '2027-02-03', '遅刻・早退申請']);
$e = G::filter_monthly_submit(null, 10, '2026-12');
t('審査中の有給がある月度は提出できない', [$e->get_error_code(), str_contains($e->get_error_message(), "申請番号{$p}（有給休暇申請")], ['pending_application', true]);
t('審査中の残業申請がある月度も提出できない', str_contains(G::filter_monthly_submit(null, 10, '2027-02')->get_error_message(), "申請番号{$ot}（残業申請・2月3日（水）・審査中）"), true);
t('差し戻し中の遅刻・早退申請がある月度も提出できない', str_contains(G::filter_monthly_submit(null, 10, '2027-03')->get_error_message(), '差し戻し中'), true);
t('差し戻し中の有給がある月度も提出できない', str_contains(G::filter_monthly_submit(null, 10, '2027-01')->get_error_message(), '差し戻し中'), true);
t('決裁済み・下書き・取り下げ・他人の申請だけの月度は提出できる', G::filter_monthly_submit(null, 10, '2026-11'), null);
t('先のチェックのエラーはそのまま（勤怠）', G::filter_monthly_submit($prev, 10, '2026-12'), $prev);

// ── 有給の二重申請（5ab-1・A26） ──
$apply = static function (int $u, string $s, string $e, ?int $id = null): ?string {
  $x = G::filter_approval_submit(null, $u, 'paid_leave', ['leave_type' => 'half_am', 'leave_start_date' => $s, 'leave_end_date' => $e], $id);
  return $x === null ? null : $x->get_error_data()['errors']['leave_start_date'];
};
t('審査中の有給と重なると提出できない', str_contains((string) $apply(10, '2026-12-25', '2026-12-26'), "申請番号{$p}（12月24日（木）〜12月25日（金）・審査中）"), true);
t('差し戻し中の有給と重なると提出できない', str_contains((string) $apply(10, '2027-01-05', '2027-01-05'), '差し戻し中'), true);
t('決裁済みの有給と重なると提出できない', str_contains((string) $apply(10, '2026-11-10', '2026-11-10'), '決裁済み'), true);
t('差し戻しの申請自身の再提出はできる', $apply(10, '2027-01-05', '2027-01-06', $r), null);
t('再提出でも、ほかの申請と重なればできない', str_contains((string) $apply(10, '2026-12-24', '2026-12-24', $r), "申請番号{$p}（"), true);
t('下書き・取り下げ・出張・残業・遅刻早退とは重なってよい', [$apply(10, '2026-11-11', '2026-11-11'), $apply(10, '2026-11-12', '2026-11-12'), $apply(10, '2026-11-13', '2026-11-13'), $apply(10, '2027-02-03', '2027-02-03'), $apply(10, '2027-03-04', '2027-03-04')], [null, null, null, null, null]);
$app(10, $leave_type, 'cancelled', ['leave_start_date' => '2026-11-16', 'leave_end_date' => '2026-11-16']);
t('取り消した有給・他の社員の有給とは重なってよい', [$apply(10, '2026-11-16', '2026-11-16'), $apply(11, '2026-12-24', '2026-12-25')], [null, null]);

// ── 承認待ちの詳細画面の注意 ──
t('問題が無ければ注意なし', G::review_notes(10, 'paid_leave', $leave), []);
$wpdb->insert('wp_daily_attendance', ['user_id' => 10, 'work_date' => '2026-12-24', 'attendance_flag' => 'none', 'scheduled_minutes' => 480]);
$wpdb->insert('wp_daily_attendance', ['user_id' => 10, 'work_date' => '2026-12-25', 'attendance_flag' => 'holiday_work', 'scheduled_minutes' => 480]);
$wpdb->insert('wp_daily_attendance', ['user_id' => 11, 'work_date' => '2026-12-26', 'attendance_flag' => 'paid_leave', 'scheduled_minutes' => 480]);
t('期間の勤怠フラグを読む（本人だけ）', \IMS\Module\Attendance\DailyAttendanceRepository::flags_in_range(10, '2026-12-24', '2026-12-26'), ['2026-12-24' => 'none', '2026-12-25' => 'holiday_work']);
$notes = G::review_notes(10, 'paid_leave', $leave);
t('別のフラグがあれば注意', [count($notes), str_contains($notes[0], '12月25日（金） 休日出勤')], [1, true]);
MS::$locked = ['10:2026-12'];
$notes = G::review_notes(10, 'paid_leave', ['leave_start_date' => '2026-12-25', 'leave_end_date' => '2026-12-27']);
t('法定休日・提出済み・別のフラグをまとめて出す', [count($notes), str_contains($notes[0], '法定休日'), str_contains($notes[1], '提出されている'), str_contains($notes[2], '休日出勤')], [3, true, true, true]);
MS::$locked = [];
t('有給以外は注意なし', G::review_notes(10, 'overtime', $leave), []);
t('日付が壊れていれば注意なし', G::review_notes(10, 'paid_leave', ['leave_start_date' => 'x']), []);

foreach (['wp_approval_types', 'wp_approvals', 'wp_approval_meta', 'wp_daily_attendance'] as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
