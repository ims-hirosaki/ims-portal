<?php
namespace IMS\Module\Approval { function error_log($m) { $GLOBALS['logged'][] = $m; return true; } }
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
    public static function get_first_approver_id(int $u): ?int { return [10 => 20, 20 => 20][$u] ?? null; }
    public static function get_final_approver_id(int $u): ?int { return 30; }
    public static function is_retired(int $u): bool { return false; }
  }
}
namespace {
// 5h 決裁（実DB。ApprovalService::decide・ApprovalRepository::apply_decision）：現在の承認者だけ・コメント必須・同時操作の防止・決裁完了の連動で失敗したら戻す
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v, $o = 0) { return json_encode($v, $o); }
$GLOBALS['now'] = '2026-12-17 10:00:00';
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-17' : $GLOBALS['now']; }
function get_userdata($id) { return in_array($id, [10, 20, 30, 40], true) ? (object) ['ID' => $id] : false; }
$GLOBALS['fired'] = []; $GLOBALS['linkage'] = true; $GLOBALS['linkage_seen'] = [];
function do_action($hook, ...$a) { $GLOBALS['fired'][] = [$hook, ...$a]; }
function apply_filters($hook, $value, ...$a) {
  if ($hook !== 'ims_approval_confirm_linkage') return $value;
  global $wpdb;
  $GLOBALS['linkage_seen'][] = [(int) $a[0]['id'], (string) $a[0]['status'], (int) $wpdb->get_var('SELECT @@in_transaction')];
  if ($GLOBALS['linkage'] !== true) { $wpdb->insert('wp_approval_meta', ['approval_id' => (int) $a[0]['id'], 'meta_key' => '_linked', 'meta_value' => '1']); }
  return $GLOBALS['linkage'];
}
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class DecideTestWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new DecideTestWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/LinkageFailure.php';
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
foreach (['Schema', 'ApprovalTypeCatalog', 'Seeder', 'RouteRepository', 'ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalReviewCalculator', 'ApprovalFormDefinition', 'ApprovalRepository', 'ApprovalService'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalService as S;
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\ApprovalReviewCalculator as C;
use IMS\Module\Approval\RouteRepository;
use IMS\Module\Approval\Seeder;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
function st($id) { $r = R::find($id); return [$r['status'], (int) $r['current_step']]; }
function lastlog($id) { global $wpdb; return $wpdb->get_row("SELECT step_order, approver_id, action, comment, acted_at FROM wp_approval_logs WHERE approval_id = $id ORDER BY id DESC LIMIT 1", ARRAY_A); }
foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'] as $tb) $wpdb->query("DELETE FROM $tb");
Seeder::seed_types();
$ids = array_column(RouteRepository::types(), 'id', 'type_code');
RouteRepository::save($ids['paid_leave'], [['step_order' => 1, 'approver_type' => 'first_approver', 'approver_user_id' => null], ['step_order' => 2, 'approver_type' => 'final_approver', 'approver_user_id' => null]], true);
$leave = ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25'];
$new = fn() => S::submit(10, $ids['paid_leave'], $leave, null)['id'];

// ステップ1：20 が承認
$id = $new();
t('承認待ち：20 に出る・30 には出ない', [array_map('intval', array_column(C::assigned_to(R::pending_with_steps(), 20), 'id')), C::assigned_to(R::pending_with_steps(), 30)], [[$id], []]);
t('次のステップの人（30）は先に承認できない', S::decide(30, $id, 'approve', '', 1)->get_error_code(), 'forbidden');
t('ルート外の人は見つからない扱い', S::decide(40, $id, 'approve', '', 1)->get_error_code(), 'not_found');
t('申請者本人も見つからない扱い', S::decide(10, $id, 'approve', '', 1)->get_error_code(), 'not_found');
t('不正な操作', S::decide(20, $id, 'cancel', 'x', 1)->get_error_code(), 'validation');
t('画面を開いたときとステップが違えば止める', S::decide(20, $id, 'approve', '', 2)->get_error_code(), 'invalid_status');
t('長すぎるコメント', S::decide(20, $id, 'approve', str_repeat('あ', 2001), 1)->get_error_code(), 'validation');
$GLOBALS['fired'] = [];
$GLOBALS['now'] = '2026-12-17 11:00:00';
t('20 が承認できる（コメント任意）', S::decide(20, $id, 'approve', '', 1), ['status' => 'pending', 'current_step' => 2]);
t('ステップ2へ進む', st($id), ['pending', 2]);
t('ログ：ステップ1の承認・コメントなし', lastlog($id), ['step_order' => '1', 'approver_id' => '20', 'action' => 'step_approved', 'comment' => null, 'acted_at' => '2026-12-17 11:00:00']);
t('お知らせ：次の承認者（30）を添える', $GLOBALS['fired'], [['ims_approval_decided', $id, 'step_approved', 20, 30]]);
t('承認待ち：30 に移る', [C::assigned_to(R::pending_with_steps(), 20), array_map('intval', array_column(C::assigned_to(R::pending_with_steps(), 30), 'id'))], [[], [$id]]);
t('同じ画面からもう一度押しても二重にならない', S::decide(20, $id, 'approve', '', 1)->get_error_code(), 'invalid_status');
t('済んだ人（20）は今は操作できない', S::decide(20, $id, 'approve', '', 2)->get_error_code(), 'forbidden');
t('連動はまだ呼ばれない', $GLOBALS['linkage_seen'], []);

// ステップ2：30 が最終承認
$GLOBALS['now'] = '2026-12-17 12:00:00';
t('30 が最終承認できる', S::decide(30, $id, 'approve', '問題ありません', 2), ['status' => 'confirmed', 'current_step' => 2]);
t('決裁完了・決裁日時', [st($id), R::find($id)['confirmed_at']], [['confirmed', 2], '2026-12-17 12:00:00']);
t('ログ：最終承認とコメント', lastlog($id), ['step_order' => '2', 'approver_id' => '30', 'action' => 'final_approved', 'comment' => '問題ありません', 'acted_at' => '2026-12-17 12:00:00']);
t('連動はトランザクションの中で、決裁直前の行を渡して呼ぶ', $GLOBALS['linkage_seen'], [[$id, 'pending', 1]]);
t('お知らせ：最終承認には次の人は無い', end($GLOBALS['fired']), ['ims_approval_decided', $id, 'final_approved', 30, null]);
t('決裁完了後は操作できない', S::decide(30, $id, 'reject', 'x', 2)->get_error_code(), 'invalid_status');

// 差し戻し・却下はコメント必須
$id2 = $new();
$e = S::decide(20, $id2, 'reject', '　 ', 1);
t('差し戻しはコメント必須（全角スペースだけも不可）', [$e->get_error_code(), $e->get_error_data()['errors']['comment']], ['validation', 'コメントの入力が必須です。']);
t('却下もコメント必須', S::decide(20, $id2, 'dismiss', '', 1)->get_error_code(), 'validation');
t('差し戻しできる', S::decide(20, $id2, 'reject', '日付を確認してください', 1), ['status' => 'rejected', 'current_step' => 1]);
t('ログ：差し戻し', [lastlog($id2)['action'], lastlog($id2)['comment']], ['rejected', '日付を確認してください']);
t('差し戻し中（自分起因）は 20 に1件', [R::count_rejected_by(20), R::count_rejected_by(30)], [1, 0]);
t('差し戻し中は承認できない', S::decide(20, $id2, 'approve', '', 1)->get_error_code(), 'invalid_status');
S::submit(10, $ids['paid_leave'], $leave, $id2);
t('再提出されたら差し戻し中から外れる', R::count_rejected_by(20), 0);
t('却下できる', S::decide(20, $id2, 'dismiss', '重複した申請です', 1), ['status' => 'dismissed', 'current_step' => 1]);
t('却下後は再提出できない', S::submit(10, $ids['paid_leave'], $leave, $id2)->get_error_code(), 'invalid_status');

// A31：画面を開いたあとに再提出されていたら、決裁を止める
$GLOBALS['now'] = '2026-12-17 13:00:00';
$id5 = $new(); $opened = R::find($id5)['submitted_at'];
S::decide(20, $id5, 'reject', '日付を直してください', 1, $opened);
$GLOBALS['now'] = '2026-12-17 13:05:00';
S::submit(10, $ids['paid_leave'], ['leave_start_date' => '2026-12-28', 'leave_end_date' => '2026-12-28'] + $leave, $id5);
foreach (['approve' => '', 'reject' => 'x', 'dismiss' => 'x'] as $act => $c) {
    $e = S::decide(20, $id5, $act, $c, 1, $opened);
    t("A31：古い画面からの $act は止める", [is_wp_error($e) ? [$e->get_error_code(), $e->get_error_message()] : $e, st($id5)], [['invalid_status', R::RESUBMITTED_MESSAGE], ['pending', 1]]);
}
t('A31：提出日時が送られてこないときも止める', S::decide(20, $id5, 'approve', '', 1, '')->get_error_code(), 'invalid_status');
t('A31：書き込みの直前（行のロック後）にも確かめる', [R::apply_decision($id5, 1, 'pending', 2, 'step_approved', 20, null, $opened)->get_error_message(), st($id5)], [R::RESUBMITTED_MESSAGE, ['pending', 1]]);
t('A31：開き直せば決裁できる', S::decide(20, $id5, 'dismiss', '重複です', 1, R::find($id5)['submitted_at'])['status'], 'dismissed');
$GLOBALS['now'] = '2026-12-17 12:00:00';

// 決裁完了の連動が失敗したら全部戻す
$id3 = $new();
S::decide(20, $id3, 'approve', '', 1);
$GLOBALS['linkage'] = new WP_Error('linkage_failed', '有給の反映に失敗しました。');
$GLOBALS['fired'] = [];
t('連動が失敗したら決裁しない（理由を返す）', S::decide(30, $id3, 'approve', '', 2)->get_error_message(), '有給の反映に失敗しました。');
t('ステータス・ステップは承認前のまま', [st($id3), R::find($id3)['confirmed_at']], [['pending', 2], null]);
t('最終承認のログも残らない', lastlog($id3)['action'], 'step_approved');
t('連動が書いたものも残らない', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_approval_meta WHERE approval_id = $id3 AND meta_key = '_linked'"), 0);
t('決裁のお知らせは出さない（連動失敗のお知らせだけ）', array_column($GLOBALS['fired'], 0), ['ims_approval_linkage_failed']);
// A21：失敗は記録に残り、人事・管理者向けのお知らせが1回出る
$fail = json_decode((string) $wpdb->get_var("SELECT meta_value FROM wp_approval_meta WHERE approval_id = $id3 AND meta_key = '_linkage_failure' ORDER BY id DESC LIMIT 1"), true);
t('A21：失敗の記録（操作・だれ・コード・内容・日時）', $fail, ['at' => $GLOBALS['now'], 'operation' => 'confirm', 'actor_id' => 30, 'code' => 'linkage_failed', 'message' => '有給の反映に失敗しました。']);
t('A21：お知らせに申請番号と記録を渡す', $GLOBALS['fired'][0], ['ims_approval_linkage_failed', $id3, $fail]);
t('A21：エラーログにも1行残す', str_contains((string) end($GLOBALS['logged']), "稟議 #$id3 の決裁完了の連動（勤怠・経費への反映）に失敗"), true);
$GLOBALS['linkage'] = false;
t('連動が false を返したときも戻す', S::decide(30, $id3, 'approve', '', 2)->get_error_code(), 'linkage_failed');
t('A21：失敗するたびに記録が増える（上書きしない）', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_approval_meta WHERE approval_id = $id3 AND meta_key = '_linkage_failure'"), 2);
$GLOBALS['linkage'] = true;
t('連動が直れば決裁できる', S::decide(30, $id3, 'approve', '', 2)['status'], 'confirmed');

// 本人が承認者のステップを飛ばした申請（申請者20：確認者が本人 → 30 だけ）
$id4 = S::submit(20, $ids['paid_leave'], $leave, null)['id'];
t('飛ばした人（20）は見られない・操作できない', S::decide(20, $id4, 'approve', '', 1)->get_error_code(), 'not_found');
t('総ステップ1なので 30 の承認で決裁完了', S::decide(30, $id4, 'approve', '', 1)['status'], 'confirmed');

// 今月決裁した件数
t('今月決裁した件数（承認・差し戻し・却下）', [R::count_decided_by(20, '2026-12-01 00:00:00', '2027-01-01 00:00:00'), R::count_decided_by(30, '2026-12-01 00:00:00', '2027-01-01 00:00:00')], [6, 3]);
t('翌月には数えない', R::count_decided_by(20, '2027-01-01 00:00:00', '2027-02-01 00:00:00'), 0);
t('種類の名前つきで1件読む', [R::find_with_type($id)['type_code'], R::find_with_type(99999)], ['paid_leave', null]);

foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'] as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
