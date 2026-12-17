<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Support {
  final class UserRepository { public static $retired = []; public static function is_retired(int $u): bool { return in_array($u, self::$retired, true); } }
}
namespace IMS\Core {
  final class Router { public static function is_dashboard_request(): bool { return true; } }
}
namespace IMS\Module\Approval {
  final class ApprovalViewParts { public static function user_name(int $u): string { return "社員$u"; } }
  final class ApprovalPage { public static function url(array $a): string { return 'https://portal/approval/?' . http_build_query($a); } }
}
namespace {
// 5o-1・5o-2 ダッシュボードへの稟議の寄与（実DB。ApprovalDashboard）：承認待ちは現在のステップの承認者だけ・差し戻しは本人の分・🔔の数・タイル・退職者には出さない
function __($s, $d = null) { return $s; }
function user_can($u, $cap) { return $cap === 'ims_approve' && in_array($u, [20, 30], true); }
function current_time($f) { return '2026'; }
function add_action($h, $cb, $p = 10, $n = 1) { $GLOBALS['hooks'][$h][] = $cb; }
function add_filter($h, $cb, $p = 10, $n = 1) { $GLOBALS['hooks'][$h][] = $cb; }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class DashWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new DashWpdb;
foreach (['Schema', 'ApprovalTypeCatalog', 'ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalReviewCalculator', 'ApprovalRepository', 'ApprovalDashboardCalculator', 'ApprovalDashboard'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalDashboard as D;
use IMS\Module\Approval\ApprovalRouteResolver as RR;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tables = ['wp_approval_types', 'wp_approvals', 'wp_approval_meta'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'overtime', 'type_name' => '残業申請']); $ot = $wpdb->insert_id;
$steps = RR::encode_snapshot([['order' => 1, 'type' => 'first_approver', 'approver_id' => 20, 'skipped' => false], ['order' => 2, 'type' => 'final_approver', 'approver_id' => 30, 'skipped' => false]]);
$app = function (int $uid, string $status, int $step) use ($wpdb, $ot, $steps): void {
  $wpdb->insert('wp_approvals', ['user_id' => $uid, 'approval_type_id' => $ot, 'status' => $status, 'current_step' => $step, 'total_steps' => 2, 'submitted_at' => '2026-12-17 09:00:00']);
  $wpdb->insert('wp_approval_meta', ['approval_id' => $wpdb->insert_id, 'meta_key' => '_route_snapshot', 'meta_value' => $steps]);
};
$app(10, 'pending', 1); $app(11, 'pending', 1); $app(12, 'pending', 2);
$app(10, 'rejected', 1); $app(10, 'rejected', 1); $app(11, 'rejected', 1); $app(10, 'confirmed', 2); $app(10, 'draft', 1);

D::init();
t('フックに登録する', [count($GLOBALS['hooks']['ims_portal_register_tile']), count($GLOBALS['hooks']['ims_portal_summary_contribute']), count($GLOBALS['hooks']['ims_portal_dashboard_top'])], [1, 1, 2]);
t('上長：承認待ち2件（ステップ1の分だけ）', D::counts(20), ['pending' => 2, 'returned' => 0]);
t('最終管理者：承認待ち1件', D::counts(30), ['pending' => 1, 'returned' => 0]);
t('本人：差し戻し2件', D::counts(10), ['pending' => 0, 'returned' => 2]);

$s = D::contribute_summary(['badge_count' => ['timecard' => 1]], 20);
t('summary に寄与（🔔は他のモジュールと並べる）', [$s['badge_count'], $s['pending_approvals'], $s['returned_approvals']], [['timecard' => 1, 'approval' => 2], 2, 0]);
t('承認者には承認待ち一覧（提出の古い順）', [$s['approver_widgets']['pending_list']['total'], array_column($s['approver_widgets']['pending_list']['items'], 'applicant'), $s['approver_widgets']['pending_list']['items'][0]['url']], [2, ['社員10', '社員11'], 'https://portal/approval/?tab=review&id=' . $s['approver_widgets']['pending_list']['items'][0]['id']]);
t('🔔を押したら開く画面（承認待ちだけ → 承認待ち、差し戻しあり → 申請履歴）', [$s['badge_links']['approval'], D::contribute_summary([], 10)['badge_links']['approval']['url']], [['url' => 'https://portal/approval/?tab=review', 'order' => 10], 'https://portal/approval/?tab=history']);
t('他のモジュールのウィジェットは残す', D::contribute_summary(['approver_widgets' => ['team_today' => [1]]], 30)['approver_widgets']['team_today'], [1]);
t('承認者でない人には一覧を足さない', array_key_exists('approver_widgets', D::contribute_summary([], 10)), false);
t('summary：未ログインは触らない', D::contribute_summary([], 0), []);
\IMS\Support\UserRepository::$retired = [11];
t('summary：退職者は触らない', D::contribute_summary(['x' => 1], 11), ['x' => 1]);

class Reg { public static $tiles = []; public static function add(array $t): void { self::$tiles[] = $t; } }
D::register_tile(Reg::class);
$tile = Reg::$tiles[0];
t('タイルの登録', [$tile['id'], $tile['url'], $tile['caps'], $tile['priority']], ['approval', '/portal/approval/', ['ims_use_portal'], 40]);
t('タイルのバッジ', [($tile['badge'])(10), ($tile['badge'])(20), ($tile['badge'])(30 + 99), ($tile['badge'])(11)], [['text' => '差し戻し 2', 'tone' => 'danger'], ['text' => '承認待ち 2', 'tone' => 'warning'], null, null]);
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
