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
  // 申請者10：確認者20・最終管理者30。30は退職にできる。
  final class UserRepository {
    public static function get_scheduled_work_hours(int $u): float { return 8.0; }
    public static array $first = [10 => 20];
    public static array $final = [10 => 30, 20 => 30];
    public static array $retired = [];
    public static function get_first_approver_id(int $u): ?int { return self::$first[$u] ?? null; }
    public static function get_final_approver_id(int $u): ?int { return self::$final[$u] ?? null; }
    public static function is_retired(int $u): bool { return in_array($u, self::$retired, true); }
  }
}
namespace {
// 5f-2 提出（実DB。5g で提出ログ。ApprovalService::submit・ApprovalRepository::submit）：必須チェック・承認者の固定・下書きだけ・本人だけ・失敗時は何も残さない
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function get_user_meta($u, $k, $s = false) { return ''; }
function is_wp_error($x) { return $x instanceof WP_Error; }
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-17' : '2026-12-17 10:00:00'; }
function get_userdata($id) { return in_array($id, [10, 20, 30, 40], true) ? (object) ['ID' => $id] : false; }
$GLOBALS['fired'] = [];
function do_action($hook, ...$args) { $GLOBALS['fired'][] = [$hook, ...$args]; }
$GLOBALS['submit_check'] = null;
function apply_filters($hook, $value, ...$a) { if ($hook === 'ims_approval_submit_check') { $GLOBALS['submit_check_args'] = $a; return $GLOBALS['submit_check'] ?? $value; } return $value; }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class SubmitTestWpdb extends MiniWpdb {
  public $insert_id = 0; public $fail_meta = false;
  function insert($t, $d) {
    if ($this->fail_meta && $t === 'wp_approval_meta' && ($d['meta_key'] ?? '') === '_route_snapshot') { return false; }
    $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r;
  }
}
$wpdb = new SubmitTestWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
foreach (['Schema', 'ApprovalTypeCatalog', 'Seeder', 'RouteRepository', 'ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalFormDefinition', 'ApprovalRepository', 'ApprovalService', 'ReceiptRules', 'ReceiptStore'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalService as S;
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\RouteRepository;
use IMS\Module\Approval\Seeder;
use IMS\Support\UserRepository as U;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
function cnt($sql) { global $wpdb; return (int) $wpdb->get_var($sql); }
foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'] as $tb) $wpdb->query("DELETE FROM $tb");
Seeder::seed_types();
$ids = array_column(RouteRepository::types(), 'id', 'type_code');
// 年休：確認者 → 最終管理者。残業：ルートなし。
RouteRepository::save($ids['paid_leave'], [['step_order' => 1, 'approver_type' => 'first_approver', 'approver_user_id' => null], ['step_order' => 2, 'approver_type' => 'final_approver', 'approver_user_id' => null]], true);
$leave = ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25'];

// 新しく提出
$r = S::submit(10, $ids['paid_leave'], $leave, null);
t('新しく提出できる', is_array($r) && $r['id'] > 0, true);
$id = $r['id'];
$row = R::find($id);
t('審査中・ステップ1・総ステップ2・提出日時あり', [$row['status'], (int) $row['current_step'], (int) $row['total_steps'], $row['submitted_at']], ['pending', 1, 2, '2026-12-17 10:00:00']);
t('更新日時もサイトの時刻', $row['updated_at'], '2026-12-17 10:00:00');
t('入力項目が保存される', R::input_meta($id), $leave);
t('提出時点の承認者が固定される', array_map(fn($s) => [$s['type'], $s['approver_id'], $s['skipped']], R::route_snapshot($id)), [['first_approver', 20, false], ['final_approver', 30, false]]);
t('第1ステップの承認者を添えて知らせる（5i で通知に接続）', $GLOBALS['fired'], [['ims_approval_submitted', $id, 20]]);
t('承認ログに「提出」を書く（ステップ0・操作者は申請者・サイトの時刻）', $wpdb->get_row("SELECT step_order, approver_id, action, comment, acted_at FROM wp_approval_logs WHERE approval_id = $id", ARRAY_A), ['step_order' => '0', 'approver_id' => '10', 'action' => 'submitted', 'comment' => null, 'acted_at' => '2026-12-17 10:00:00']);

// 提出後に 01 の設定が変わっても、固定した承認者は変わらない
U::$first[10] = 40;
t('あとで上長が変わっても固定した承認者のまま', R::route_snapshot($id)[0]['approver_id'], 20);
U::$first[10] = 20;

// 下書きから提出
$d = S::save_draft(10, $ids['paid_leave'], ['leave_type' => 'full', 'leave_start_date' => '2026-12-28'], null)['id'];
$wpdb->insert('wp_approval_meta', ['approval_id' => $d, 'meta_key' => '_route_snapshot', 'meta_value' => '{"old":1}']);
$e = S::submit(10, $ids['paid_leave'], ['leave_type' => 'full'], $d);
t('必須が空なら提出しない（項目ごとのエラー）', [$e->get_error_code(), array_keys($e->get_error_data()['errors'])], ['validation', ['leave_start_date', 'leave_end_date']]);
t('下書きのまま', R::find($d)['status'], 'draft');
$r = S::submit(10, $ids['paid_leave'], ['leave_type' => 'half_pm', 'leave_start_date' => '2026-12-28', 'leave_end_date' => '2026-12-28', 'reason' => '私用'], $d);
t('下書きを提出できる', $r, ['id' => $d]);
t('同じIDのまま審査中になる', [R::find($d)['status'], (int) R::find($d)['total_steps']], ['pending', 2]);
t('入力項目は提出した内容に入れ直す', R::input_meta($d), ['leave_type' => 'half_pm', 'leave_start_date' => '2026-12-28', 'leave_end_date' => '2026-12-28', 'reason' => '私用']);
t('承認者の記録は1件だけ（古いものは置き換え）', cnt("SELECT COUNT(*) FROM wp_approval_meta WHERE approval_id = $d AND meta_key = '_route_snapshot'"), 1);
t('二重に提出できない', S::submit(10, $ids['paid_leave'], $leave, $d)->get_error_code(), 'invalid_status');
t('リポジトリも下書きでなければ提出しない', R::submit($d, 10, $ids['paid_leave'], $leave, '{}', 1), null);
t('提出したものは下書きの一覧に出ない', array_column(R::drafts_for_user(10), 'id'), []);
t('提出したものは削除できない', S::delete_draft(10, $d)->get_error_code(), 'invalid_status');

// 他人
$d2 = S::save_draft(10, $ids['paid_leave'], [], null)['id'];
t('他人の下書きは提出できない', S::submit(20, $ids['paid_leave'], $leave, $d2)->get_error_code(), 'not_found');
t('リポジトリも他人の下書きは提出しない', R::submit($d2, 20, $ids['paid_leave'], $leave, '{}', 1), null);
t('下書きのまま（他人）', R::find($d2)['status'], 'draft');

// 承認ルート
$before = cnt('SELECT COUNT(*) FROM wp_approvals');
$ot = ['target_date' => '2026-12-18', 'overtime_start_time' => '18:00', 'overtime_end_time' => '20:00', 'reason' => '月末処理'];
$e = S::submit(10, $ids['overtime'], $ot, null);
t('ルートの無い種類は提出しない', [$e->get_error_code(), str_contains($e->get_error_message(), '承認ルートがまだ設定されていない')], ['route', true]);
U::$retired = [30];
$e = S::submit(10, $ids['paid_leave'], $leave, null);
t('承認者が退職していれば提出しない', [$e->get_error_code(), str_contains($e->get_error_message(), '2 番目')], ['route', true]);
U::$retired = [];
// 5j-2：提出前チェック（ims_approval_submit_check）がエラーを返したら提出しない
$GLOBALS['submit_check'] = new WP_Error('validation', '入力内容を確認してください。', ['errors' => ['leave_start_date' => '法定休日']]);
$e = S::submit(10, $ids['paid_leave'], $leave, null);
t('提出前チェックのエラーで提出しない', [$e->get_error_code(), $e->get_error_data()['errors']['leave_start_date']], ['validation', '法定休日']);
t('提出前チェックには申請者・フォーム・入力チェック済みの入力が渡る', [$GLOBALS['submit_check_args'][0], $GLOBALS['submit_check_args'][1], $GLOBALS['submit_check_args'][2]['leave_start_date']], [10, 'paid_leave', $leave['leave_start_date']]);
$GLOBALS['submit_check'] = null;
t('提出できなかった申請は作られない', cnt('SELECT COUNT(*) FROM wp_approvals'), $before);

// 本人が承認者のステップは飛ばす（申請者20の確認者が本人）
U::$first[20] = 20;
$r = S::submit(20, $ids['paid_leave'], $leave, null);
$snap = R::route_snapshot($r['id']);
t('本人のステップを飛ばして総ステップ1', [(int) R::find($r['id'])['total_steps'], $snap[0]['skipped'], $snap[1]['approver_id']], [1, true, 30]);
t('第1ステップの承認者は飛ばした次の人', end($GLOBALS['fired']), ['ims_approval_submitted', $r['id'], 30]);

// 種類
t('経費精算は領収書が無いと提出できない（5m-1）', S::submit(10, $ids['expense'], [], null)->get_error_data()['errors']['receipt_file'] ?? null, '領収書のファイルを添付してください。');
$wpdb->query("UPDATE wp_approval_types SET is_active = 0 WHERE id = {$ids['paid_leave']}");
t('使わない種類は提出できない', S::submit(10, $ids['paid_leave'], $leave, null)->get_error_code(), 'validation');
$wpdb->query("UPDATE wp_approval_types SET is_active = 1 WHERE id = {$ids['paid_leave']}");

// 書き込みに失敗したら何も残さない
$before = [cnt('SELECT COUNT(*) FROM wp_approvals'), cnt('SELECT COUNT(*) FROM wp_approval_meta')];
$wpdb->fail_meta = true;
t('新規提出の途中で失敗すると db_error', S::submit(10, $ids['paid_leave'], $leave, null)->get_error_code(), 'db_error');
t('申請も入力項目も残らない', [cnt('SELECT COUNT(*) FROM wp_approvals'), cnt('SELECT COUNT(*) FROM wp_approval_meta')], $before);
t('失敗した提出のログも残らない', cnt("SELECT COUNT(*) FROM wp_approval_logs WHERE approval_id NOT IN (SELECT id FROM wp_approvals)"), 0);
$d3 = (function () use ($ids) { global $wpdb; $wpdb->fail_meta = false; $x = S::save_draft(10, $ids['paid_leave'], ['reason' => '元の内容'], null)['id']; $wpdb->fail_meta = true; return $x; })();
t('下書きの提出の途中で失敗すると db_error', S::submit(10, $ids['paid_leave'], $leave, $d3)->get_error_code(), 'db_error');
t('下書きは元のまま', [R::find($d3)['status'], R::input_meta($d3)], ['draft', ['reason' => '元の内容']]);
$wpdb->fail_meta = false;

foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'] as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
