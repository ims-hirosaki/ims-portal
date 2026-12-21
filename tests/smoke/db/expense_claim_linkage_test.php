<?php
namespace IMS\Module\Approval { function error_log($m) { $GLOBALS['logged'][] = $m; return true; } }
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Attendance {
  // 締め日が15日の月度をまねる（16日以降は翌月度）
  final class SalaryCycleSettings {
    public static function year_month_for_date(string $d): string { $t = new \DateTimeImmutable($d); return (int) $t->format('d') > 15 ? $t->modify('first day of next month')->format('Y-m') : $t->format('Y-m'); }
  }
}
namespace {
// 5m-2 経費精算・出張手当の決裁完了で事業別経費に記録・管理者取消で「取消」（実DB。ExpenseClaimLinkage・apply_decision・apply_cancel）
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v, $o = 0) { return json_encode($v, $o); }
function do_action($hook, ...$a) { $GLOBALS['fired'][] = [$hook, ...$a]; }
function current_time($f) { return '2026-12-17 10:00:00'; }
$GLOBALS['fail_snapshot'] = false; $GLOBALS['other_fail'] = false;
function apply_filters($hook, $value, ...$a) {
  if ($hook === 'ims_approval_confirm_linkage') { $v = \IMS\Module\Approval\ExpenseClaimLinkage::filter_confirm_linkage($value, ...$a); return $GLOBALS['other_fail'] ? false : $v; }
  if ($hook === 'ims_approval_cancel_linkage') { $v = \IMS\Module\Approval\ExpenseClaimLinkage::filter_cancel_linkage($value, ...$a); return $GLOBALS['other_fail'] ? false : $v; }
  return $value;
}
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class ClaimWpdb extends MiniWpdb {
  public $insert_id = 0;
  function insert($t, $d) { if ($GLOBALS['fail_snapshot'] && ($d['meta_key'] ?? '') === '_rollback_snapshot') return false; $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; }
}
$wpdb = new ClaimWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/LinkageFailure.php';
foreach (['Schema', 'ApprovalTypeCatalog', 'ApprovalStateMachine', 'ApprovalRepository', 'ExpenseClaimCalculator', 'ExpenseClaimRepository', 'ExpenseClaimLinkage'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalRepository as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tables = ['wp_approval_types', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs', 'wp_expense_claims'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'expense', 'type_name' => '経費精算申請']); $ex = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'trip_allowance', 'type_name' => '出張手当申請']); $ta = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'business_trip', 'type_name' => '出張申請']); $bt = $wpdb->insert_id;
$app = function (int $type, array $meta) use ($wpdb): int {
  $wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $type, 'status' => 'pending', 'current_step' => 1, 'total_steps' => 1]);
  $id = $wpdb->insert_id;
  foreach ($meta as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
  return $id;
};
$confirm = fn(int $id) => R::apply_decision($id, 1, 'confirmed', 1, 'final_approved', 30, null);
$cancel  = fn(int $id) => R::apply_cancel($id, 5, '二重申請のため');
$claims  = fn(int $id) => $wpdb->get_results("SELECT user_id, business_id, target_year_month, amount, claim_type, is_cancelled FROM wp_expense_claims WHERE approval_id = $id ORDER BY id");
$snap    = fn(int $id) => json_decode((string) R::rollback_snapshot($id), true);

// 経費精算
$a = $app($ex, ['expense_date' => '2027-01-20', 'payee' => '弘前文具店', 'amount' => '3300', 'business_id' => '2', 'purpose' => '文具', 'receipt_file' => str_repeat('a', 32)]);
t('経費：決裁できる', $confirm($a), true);
t('経費：1行記録（発生日 1/20 は 2月度）', $claims($a), [['user_id' => '10', 'business_id' => '2', 'target_year_month' => '2027-02', 'amount' => '3300', 'claim_type' => 'expense', 'is_cancelled' => '0']]);
t('経費：元に戻す記録に行の ID', [$snap($a)['type'], $snap($a)['claim_id'] === (int) $wpdb->get_var("SELECT id FROM wp_expense_claims WHERE approval_id = $a")], ['expense_claim', true]);

// 出張手当
$b = $app($ta, ['period_start' => '2027-01-10', 'period_end' => '2027-01-12', 'allowance_amount' => '12000', 'business_id' => '1', 'description' => 'x']);
$confirm($b);
t('出張手当：終了日 1/12 は 1月度', $claims($b), [['user_id' => '10', 'business_id' => '1', 'target_year_month' => '2027-01', 'amount' => '12000', 'claim_type' => 'trip_allowance', 'is_cancelled' => '0']]);

// 出張申請は記録しない
$c = $app($bt, ['trip_start_date' => '2027-01-10', 'trip_end_date' => '2027-01-12', 'destination' => '東京']);
t('出張申請は記録しない', [$confirm($c), $claims($c), R::rollback_snapshot($c)], [true, [], null]);

// 失敗したら全部戻す
$d = $app($ex, ['expense_date' => '2027-01-05', 'amount' => '100', 'business_id' => '1']);
$GLOBALS['fail_snapshot'] = true;
t('記録の保存に失敗すると linkage_failed', $confirm($d)->get_error_code(), 'linkage_failed');
$GLOBALS['fail_snapshot'] = false;
t('経費の行も残らず審査中のまま', [$claims($d), (string) R::find($d)['status']], [[], 'pending']);
$GLOBALS['other_fail'] = true;
t('他の連動が失敗しても行は残らない', [$confirm($d)->get_error_code(), $claims($d)], ['linkage_failed', []]);
$GLOBALS['other_fail'] = false;
$e = $app($ex, ['expense_date' => '2027-01-05', 'amount' => '100', 'business_id' => '']);
t('入力が読めなければ決裁できない', [$confirm($e)->get_error_message(), $claims($e)], ['申請内容（紐付け事業）が読み取れないため、経費に記録できません。管理者に連絡してください。', []]);

// 管理者取消
$GLOBALS['other_fail'] = true;
t('取消：他の連動が失敗したら取消の印も戻る', [$cancel($a)->get_error_code(), $claims($a)[0]['is_cancelled'], (string) R::find($a)['status']], ['linkage_failed', '0', 'confirmed']);
$GLOBALS['other_fail'] = false;
t('取消：取り消せる', $cancel($a), true);
t('取消：行は消さずに is_cancelled = 1', [count($claims($a)), $claims($a)[0]['is_cancelled'], $claims($a)[0]['amount']], [1, '1', '3300']);
t('取消：出張手当も', [$cancel($b), $claims($b)[0]['is_cancelled']], [true, '1']);
t('取消：記録の無い出張申請は状態だけ', [$cancel($c), (string) R::find($c)['status']], [true, 'cancelled']);
// すでに取消の印が付いている（手で直した等）行は、取消を止める
$g = $app($ex, ['expense_date' => '2027-01-06', 'amount' => '500', 'business_id' => '1']);
$confirm($g);
$wpdb->query("UPDATE wp_expense_claims SET is_cancelled = 1 WHERE approval_id = $g");
t('取消：行が見つからない・取消済みなら止める', [$cancel($g)->get_error_code(), (string) R::find($g)['status']], ['linkage_failed', 'confirmed']);

foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
