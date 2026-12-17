<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Support {
  final class Capabilities { public static function can_use_portal(): bool { return true; } }
}
namespace {
// 5o-3 有給で通勤交通費を0円にしたお知らせ（実DB。PaidLeaveTravelNotice）：決裁の連動の間だけ集める・最終承認で本人に足す・
// 決裁が戻ったら捨てる・本人以外の0円は数えない・管理者取消と「確認しました」で消す
$GLOBALS['meta'] = [];
function get_user_meta($u, $k, $single = false) { return $GLOBALS['meta'][$u][$k] ?? ''; }
function update_user_meta($u, $k, $v) { $GLOBALS['meta'][$u][$k] = $v; return true; }
function delete_user_meta($u, $k) { unset($GLOBALS['meta'][$u][$k]); return true; }
function current_time($f) { return '2026-12-17 10:00:00'; }
function add_action($h, $cb, $p = 10, $n = 1) { $GLOBALS['hooks'][$h][] = $cb; }
function do_action($h, ...$a) { foreach ($GLOBALS['hooks'][$h] ?? [] as $cb) $cb(...$a); }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class NoticeWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new NoticeWpdb;
foreach (['Schema', 'ApprovalTypeCatalog', 'ApprovalStateMachine', 'ApprovalRepository', 'ApprovalNotificationBuilder', 'PaidLeaveTravelNoticeCalculator', 'PaidLeaveTravelNotice'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\PaidLeaveTravelNotice as N;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tables = ['wp_approval_types', 'wp_approvals'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'paid_leave', 'type_name' => '年休申請']); $pl = $wpdb->insert_id;
$app = function () use ($wpdb, $pl): int { $wpdb->insert('wp_approvals', ['user_id' => 10, 'approval_type_id' => $pl, 'status' => 'confirmed', 'current_step' => 1, 'total_steps' => 1]); return $wpdb->insert_id; };
$notices = fn(int $u) => $GLOBALS['meta'][$u][N::META] ?? null;
N::init();

$a = $app();
do_action('ims_travel_commute_zeroed', 10, '2026-12-19', 648); // 集めていないときは数えない
N::begin($a, 10);
do_action('ims_travel_commute_zeroed', 10, '2026-12-21', 648);
do_action('ims_travel_commute_zeroed', 10, '2026-12-20', 324);
do_action('ims_travel_commute_zeroed', 10, '2026-12-20', 324); // 往路・復路で2回来ても1日
do_action('ims_travel_commute_zeroed', 11, '2026-12-20', 648); // 別の人
N::end();
do_action('ims_travel_commute_zeroed', 10, '2026-12-22', 648); // 終わったあと
do_action('ims_approval_decided', $a, 'final_approved', 4, null);
t('最終承認で本人のお知らせに足す', $notices(10), [['approval_id' => $a, 'dates' => ['2026-12-20', '2026-12-21'], 'created_at' => '2026-12-17 10:00:00']]);
t('別の人には足さない', $notices(11), null);
do_action('ims_approval_decided', $a, 'final_approved', 4, null);
t('同じ決裁でもう一度来ても増えない', count($notices(10)), 1);

// 決裁が戻った（連動の途中で失敗）→ 次の begin で捨てられ、保存しない
$b = $app();
N::begin($b, 10);
do_action('ims_travel_commute_zeroed', 10, '2026-12-24', 648);
N::end();
// ims_approval_decided は来ない（決裁が戻ったため）
N::begin($b, 10); N::end(); // 承認者がやり直した。今度は0円にする日が無かった
do_action('ims_approval_decided', $b, 'final_approved', 4, null);
t('戻った決裁の分は残らない', array_column($notices(10), 'approval_id'), [$a]);

// 途中の承認では足さない
$c = $app();
N::begin($c, 10); do_action('ims_travel_commute_zeroed', 10, '2026-12-25', 648); N::end();
do_action('ims_approval_decided', $c, 'step_approved', 4, 5);
t('途中の承認では足さない', array_column($notices(10), 'approval_id'), [$a]);

// 0円にする日が無ければ何もしない
$d = $app();
N::begin($d, 10); N::end();
do_action('ims_approval_decided', $d, 'final_approved', 4, null);
t('0円にした日が無ければ足さない', count($notices(10)), 1);

// 消す
$e = $app();
N::begin($e, 10); do_action('ims_travel_commute_zeroed', 10, '2026-12-28', 648); N::end();
do_action('ims_approval_decided', $e, 'final_approved', 4, null);
t('2件になる（新しい順）', array_column($notices(10), 'approval_id'), [$e, $a]);
do_action('ims_approval_cancelled', $e, 5);
t('管理者取消で消す', array_column($notices(10), 'approval_id'), [$a]);
N::dismiss(11, $a);
t('他の人の「確認しました」では消えない', count($notices(10)), 1);
N::dismiss(10, $a);
t('最後の1件を消したら保存値も消す', array_key_exists(N::META, $GLOBALS['meta'][10]), false);
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
