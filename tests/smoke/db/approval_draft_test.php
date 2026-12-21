<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Attendance {
  final class BusinessRepository { public static function all(bool $inactive = true): array { return [['business_id' => 1, 'business_name' => '本社業務'], ['business_id' => 2, 'business_name' => '氷河期支援']]; } }
}
namespace IMS\Support {
  final class UserRepository { public static function get_scheduled_work_hours(int $u): float { return 8.0; } }
}
namespace {
// 5f-1 下書きの保存・更新・削除（実DB。ApprovalService・ApprovalRepository）：本人だけ・下書きだけ・システムの記録は消さない・無効な種別は不可
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function get_user_meta($u, $k, $s = false) { return ''; }
function is_wp_error($x) { return $x instanceof WP_Error; }
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-17' : '2026-12-17 10:00:00'; }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class DraftTestWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new DraftTestWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
foreach (['Schema', 'ApprovalTypeCatalog', 'Seeder', 'RouteRepository', 'ApprovalStateMachine', 'ApprovalFormDefinition', 'ApprovalRepository', 'ApprovalService', 'ReceiptRules', 'ReceiptStore'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalService as S;
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\Seeder;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
foreach (['wp_approval_types', 'wp_approvals', 'wp_approval_meta'] as $tb) $wpdb->query("DELETE FROM $tb");
Seeder::seed_types();
$ids = array_column(\IMS\Module\Approval\RouteRepository::types(), 'id', 'type_code');
$wpdb->insert('wp_approval_types', ['type_code' => 'custom_1', 'type_name' => '備品購入申請', 'sort_order' => 7]);
$custom = (int) $wpdb->insert_id;

// 選べる種類
t('選べる種類：経費精算も出す（5m-1）・追加した種類は共通フォーム', array_map(fn($t) => $t['type_code'] . ':' . $t['form_key'], S::selectable_types()),
  ['paid_leave:paid_leave', 'late_early:late_early', 'expense:expense', 'overtime:overtime', 'business_trip:business_trip', 'trip_allowance:trip_allowance', 'custom_1:custom']);

// 新規保存
$r = S::save_draft(10, $ids['paid_leave'], ['leave_type' => 'full', 'leave_start_date' => '2026-12-24'], null);
t('下書きを作れる（未入力の項目があってもよい）', is_array($r) && $r['id'] > 0, true);
$id = $r['id'];
$row = R::find($id);
t('状態は下書き・提出日時は空', [$row['status'], $row['submitted_at'], (int) $row['user_id']], ['draft', null, 10]);
t('入力項目が保存される', R::input_meta($id), ['leave_type' => 'full', 'leave_start_date' => '2026-12-24']);
t('作成・更新日時はサイトの時刻（DBの時刻ではない）', [$row['created_at'], $row['updated_at']], ['2026-12-17 10:00:00', '2026-12-17 10:00:00']);

// 更新（システムの記録は残す）
$wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => '_route_snapshot', 'meta_value' => '{"x":1}']);
$r = S::save_draft(10, $ids['paid_leave'], ['leave_type' => 'half_am', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-24', 'reason' => '通院'], $id);
t('更新できる', $r, ['id' => $id]);
t('入力項目は入れ直す', R::input_meta($id), ['leave_type' => 'half_am', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-24', 'reason' => '通院']);
t('「_」で始まるシステムの記録は消さない', $wpdb->get_var("SELECT meta_value FROM wp_approval_meta WHERE approval_id = $id AND meta_key = '_route_snapshot'"), '{"x":1}');
t('同じ秒にもう一度保存しても失敗しない', S::save_draft(10, $ids['paid_leave'], ['leave_type' => 'half_am'], $id), ['id' => $id]);
t('種類を変えて保存できる（共通フォーム）', [S::save_draft(10, $custom, ['content' => '椅子'], $id), (int) R::find($id)['approval_type_id'], R::input_meta($id)], [['id' => $id], $custom, ['content' => '椅子']]);

// 入力エラー
$e = S::save_draft(10, $ids['overtime'], ['target_date' => '2030-01-01'], null);
t('形式が違えば保存しない（項目ごとのエラー）', [$e->get_error_code(), array_keys($e->get_error_data()['errors'])], ['validation', ['target_date']]);
t('保存していない', (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_approvals'), 1);

// 種類
$ex = S::save_draft(10, $ids['expense'], ['payee' => '弘前文具店'], null);
t('経費精算も下書き保存できる（5m-1。領収書は提出のときに必須）', is_array($ex) && S::delete_draft(10, $ex['id']) === true, true);
$wpdb->query("UPDATE wp_approval_types SET is_active = 0 WHERE id = {$ids['overtime']}");
t('使わない種類は保存できない', S::save_draft(10, $ids['overtime'], [], null)->get_error_code(), 'validation');
t('存在しない種類', S::save_draft(10, 99999, [], null)->get_error_code(), 'validation');

// 他人・提出済み
t('他人の下書きは更新できない', S::save_draft(11, $custom, ['content' => 'x'], $id)->get_error_code(), 'not_found');
t('他人の下書きは削除できない', S::delete_draft(11, $id)->get_error_code(), 'not_found');
$wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $custom, 'status' => 'pending', 'submitted_at' => '2026-12-16 09:00:00']);
$pend = (int) $wpdb->insert_id;
t('審査中の申請は下書きとして保存できない', S::save_draft(10, $custom, ['content' => 'x'], $pend)->get_error_code(), 'invalid_status');
t('審査中の申請は削除できない', S::delete_draft(10, $pend)->get_error_code(), 'invalid_status');
$wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $custom, 'status' => 'draft', 'submitted_at' => '2026-12-15 09:00:00']);
$was = (int) $wpdb->insert_id;
t('提出したことのある申請（submitted_at あり）は削除できない', S::delete_draft(10, $was)->get_error_code(), 'invalid_status');
t('リポジトリも提出歴のある行は消さない', R::delete_draft($was, 10), false);

// 下書きの一覧
// 更新日時はすべて固定する（$was を作った瞬間の実際の時刻のままにすると、実際の日付が 12/17 を過ぎた日に
// $was が一番新しくなり、並びの確認が失敗していた）。
$wpdb->query("UPDATE wp_approvals SET updated_at = '2026-12-15 09:00:00' WHERE id = $was");
$wpdb->query("UPDATE wp_approvals SET updated_at = '2026-12-17 09:00:00' WHERE id = $id");
$d2 = S::save_draft(10, $ids['late_early'], [], null)['id'];
$wpdb->query("UPDATE wp_approvals SET updated_at = '2026-12-17 09:30:00' WHERE id = $d2");
t('本人の下書きを新しい順に', array_column(R::drafts_for_user(10), 'id'), [$d2, $id, $was]);
t('他人の下書きは出ない', R::drafts_for_user(11), []);

// 削除
t('下書きを削除できる', S::delete_draft(10, $id), true);
t('申請も入力項目も残らない', [(int) $wpdb->get_var("SELECT COUNT(*) FROM wp_approvals WHERE id = $id"), (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_approval_meta WHERE approval_id = $id")], [0, 0]);
t('2回目の削除は見つからない', S::delete_draft(10, $id)->get_error_code(), 'not_found');

// 出張手当に紐付けられる出張申請
$wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $ids['business_trip'], 'status' => 'confirmed']); $t1 = (int) $wpdb->insert_id;
$wpdb->insert('wp_approval_meta', ['approval_id' => $t1, 'meta_key' => 'destination', 'meta_value' => '東京']);
$wpdb->insert('wp_approval_meta', ['approval_id' => $t1, 'meta_key' => 'trip_start_date', 'meta_value' => '2027-01-10']);
$wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $ids['business_trip'], 'status' => 'draft']);
$wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $ids['business_trip'], 'status' => 'dismissed']);
$wpdb->insert('wp_approvals', ['user_id' => 11, 'approval_type_id' => $ids['business_trip'], 'status' => 'confirmed']);
$trips = R::linkable_trips(10);
t('紐付けられるのは本人の審査中・決裁完了の出張申請だけ', [array_column($trips, 'id'), $trips[0]['destination'], $trips[0]['trip_start_date'], $trips[0]['trip_end_date']], [[$t1], '東京', '2027-01-10', '']);
t('入力チェックの情報にも入る（領収書は経費精算のときだけ読む）', S::form_context(10), ['today' => '2026-12-17', 'business_ids' => [1, 2], 'trip_ids' => [$t1], 'receipts' => [], 'scheduled_minutes' => 480]);

foreach (['wp_approval_types', 'wp_approvals', 'wp_approval_meta'] as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
