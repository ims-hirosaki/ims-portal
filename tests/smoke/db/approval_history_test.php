<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Attendance {
  final class BusinessRepository { public static function all(bool $inactive = true): array { return [['business_id' => 1, 'business_name' => '本社業務']]; } }
}
namespace IMS\Support {
  final class UserRepository {
    public static function get_scheduled_work_hours(int $u): float { return 8.0; }
    public static array $first = [10 => 20];
    public static function get_first_approver_id(int $u): ?int { return self::$first[$u] ?? null; }
    public static function get_final_approver_id(int $u): ?int { return 30; }
    public static function is_retired(int $u): bool { return false; }
  }
}
namespace {
// 5g 申請履歴（実DB）：差し戻しの再提出（ステップ1から・承認者を決め直す・種類は変えない）・取り下げ・履歴の読み出し
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
$GLOBALS['now'] = '2026-12-17 10:00:00';
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-17' : $GLOBALS['now']; }
function get_userdata($id) { return in_array($id, [10, 20, 30, 40], true) ? (object) ['ID' => $id] : false; }
function do_action(...$a) {}
$GLOBALS['submit_check'] = null;
function apply_filters($hook, $value, ...$a) { if ($hook === 'ims_approval_submit_check') { $GLOBALS['submit_check_args'] = $a; return $GLOBALS['submit_check'] ?? $value; } return $value; }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class HistTestWpdb extends MiniWpdb {
  public $insert_id = 0; public $fail_log = false;
  function insert($t, $d) { if ($this->fail_log && $t === 'wp_approval_logs') return false; $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; }
}
$wpdb = new HistTestWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
foreach (['Schema', 'ApprovalTypeCatalog', 'Seeder', 'RouteRepository', 'ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalFormDefinition', 'ApprovalRepository', 'ApprovalService'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalService as S;
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\RouteRepository;
use IMS\Module\Approval\Seeder;
use IMS\Support\UserRepository as U;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
function actions($id) { global $wpdb; return $wpdb->get_col("SELECT action FROM wp_approval_logs WHERE approval_id = $id ORDER BY id"); }
foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'] as $tb) $wpdb->query("DELETE FROM $tb");
Seeder::seed_types();
$ids = array_column(RouteRepository::types(), 'id', 'type_code');
RouteRepository::save($ids['paid_leave'], [['step_order' => 1, 'approver_type' => 'first_approver', 'approver_user_id' => null], ['step_order' => 2, 'approver_type' => 'final_approver', 'approver_user_id' => null]], true);
RouteRepository::save($ids['late_early'], [['step_order' => 1, 'approver_type' => 'first_approver', 'approver_user_id' => null]], true);
$leave = ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25'];

// 差し戻されたことにする（承認者30がステップ2で差し戻し。差し戻し本体は 5h）
$id = S::submit(10, $ids['paid_leave'], $leave, null)['id'];
$wpdb->query("UPDATE wp_approvals SET status = 'rejected', current_step = 2 WHERE id = $id");
$wpdb->insert('wp_approval_logs', ['approval_id' => $id, 'step_order' => 1, 'approver_id' => 20, 'action' => 'step_approved', 'acted_at' => '2026-12-17 11:00:00']);
$wpdb->insert('wp_approval_logs', ['approval_id' => $id, 'step_order' => 2, 'approver_id' => 30, 'action' => 'rejected', 'comment' => '日付を確認してください', 'acted_at' => '2026-12-17 12:00:00']);

// 再提出
t('再提出で種類は変えられない', S::submit(10, $ids['late_early'], [], $id)->get_error_code(), 'validation');
t('再提出でも必須は見る', S::submit(10, $ids['paid_leave'], ['leave_type' => 'full'], $id)->get_error_code(), 'validation');
t('他人は再提出できない', S::submit(20, $ids['paid_leave'], $leave, $id)->get_error_code(), 'not_found');
U::$first[10] = 40; // 差し戻しの間に上長が変わった
$GLOBALS['now'] = '2026-12-18 09:00:00';
$fixed = ['leave_type' => 'full', 'leave_start_date' => '2026-12-26', 'leave_end_date' => '2026-12-27'];
t('差し戻しを再提出できる（同じID）', S::submit(10, $ids['paid_leave'], $fixed, $id), ['id' => $id]);
$row = R::find($id);
t('審査中・ステップ1から・提出日時は再提出の時刻', [$row['status'], (int) $row['current_step'], $row['submitted_at']], ['pending', 1, '2026-12-18 09:00:00']);
t('入力項目は直した内容', R::input_meta($id), $fixed);
t('承認者は再提出の時点で決め直す', array_column(R::route_snapshot($id), 'approver_id'), [40, 30]);
t('ログ：提出・承認・差し戻し・提出（再提出）の順に残る', actions($id), ['submitted', 'step_approved', 'rejected', 'submitted']);
t('審査中のものは再提出できない', S::submit(10, $ids['paid_leave'], $fixed, $id)->get_error_code(), 'invalid_status');

// 取り下げ
t('他人は取り下げできない', S::withdraw(20, $id, '')->get_error_code(), 'not_found');
t('下書きは取り下げではなく削除', S::withdraw(10, S::save_draft(10, $ids['paid_leave'], [], null)['id'], '')->get_error_code(), 'not_found');
t('長すぎるコメントは不可', S::withdraw(10, $id, str_repeat('あ', 2001))->get_error_code(), 'validation');
$wpdb->fail_log = true;
t('ログが書けなければ取り下げない', S::withdraw(10, $id, '')->get_error_code(), 'db_error');
t('審査中のまま', R::find($id)['status'], 'pending');
$wpdb->fail_log = false;
$GLOBALS['now'] = '2026-12-18 10:00:00';
t('審査中を取り下げできる', S::withdraw(10, $id, '  予定がなくなりました  '), true);
t('取り下げになる（ステップはそのまま）', [R::find($id)['status'], (int) R::find($id)['current_step']], ['withdrawn', 1]);
t('ログ：コメントは前後の空白を除いて残す', $wpdb->get_row("SELECT step_order, approver_id, action, comment, acted_at FROM wp_approval_logs WHERE approval_id = $id ORDER BY id DESC LIMIT 1", ARRAY_A), ['step_order' => '1', 'approver_id' => '10', 'action' => 'withdrawn', 'comment' => '予定がなくなりました', 'acted_at' => '2026-12-18 10:00:00']);
t('取り下げは二度できない', S::withdraw(10, $id, '')->get_error_code(), 'invalid_status');
t('取り下げたものは再提出できない', S::submit(10, $ids['paid_leave'], $fixed, $id)->get_error_code(), 'invalid_status');
t('取り下げたものは削除できない', S::delete_draft(10, $id)->get_error_code(), 'invalid_status');

$id2 = S::submit(10, $ids['late_early'], ['target_date' => '2026-12-18', 'late_early_type' => 'late', 'expected_time' => '10:00', 'reason' => '通院'], null)['id'];
$wpdb->query("UPDATE wp_approvals SET status = 'rejected' WHERE id = $id2");
t('差し戻しも取り下げできる（空白だけのコメントは記録しない）', [S::withdraw(10, $id2, '　'), $wpdb->get_var("SELECT comment FROM wp_approval_logs WHERE approval_id = $id2 AND action = 'withdrawn'")], [true, null]);
foreach (['confirmed', 'dismissed', 'cancelled'] as $st) {
  $x = S::submit(10, $ids['late_early'], ['target_date' => '2026-12-18', 'late_early_type' => 'late', 'expected_time' => '10:00', 'reason' => '通院'], null)['id'];
  $wpdb->query("UPDATE wp_approvals SET status = '$st' WHERE id = $x");
  t("$st は取り下げできない", S::withdraw(10, $x, '')->get_error_code(), 'invalid_status');
}

// 履歴の読み出し
$hist = R::history_for_user(10);
t('履歴：下書きは出ない・本人だけ', count($hist), 5);
t('履歴：種類の名前とコードが付く', [$hist[count($hist) - 1]['type_code'], $hist[count($hist) - 1]['type_name']], ['paid_leave', '有給休暇申請']);
t('他人の履歴は空', R::history_for_user(20), []);
$det = R::details_for([$id, $id2]);
t('まとめて：入力項目（「_」の記録は除く）と承認ルート', [$det[$id]['input'], count($det[$id]['steps']), $det[$id2]['input']['reason']], [$fixed, 2, '通院']);
$logs = R::logs_for([$id, $id2, 99999]);
t('まとめて：ログは古い順', array_column($logs[$id], 'action'), ['submitted', 'step_approved', 'rejected', 'submitted', 'withdrawn']);
t('まとめて：ログの無い申請は空', $logs[99999], []);
t('まとめて：空の指定は空', [R::details_for([]), R::logs_for([])], [[], []]);
t('ログの形', $logs[$id][2], ['step_order' => 2, 'approver_id' => 30, 'action' => 'rejected', 'comment' => '日付を確認してください', 'acted_at' => '2026-12-17 12:00:00']);

foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'] as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
