<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
// 実機（本物の WordPress）で見つかった不具合の回帰テスト：
// メニューの画面として登録した関数は、WordPress が空文字の引数つきで呼ぶ（do_action の仕様）。
// 引数に配列などの型を付けていると、画面を開いた時点で致命的エラーになる。
function esc_html__($s, $d = '') { return $s; }
function current_user_can($c) { return false; } // 権限なしで guard() が止まるところまで呼ぶ
function wp_die($m = '', $t = '', $a = []) { throw new RuntimeException('wp_die'); }
function add_action(...$a) {} function add_submenu_page(...$a) {}
foreach (['IMS\\Module\\User\\Auth\\AdminAuthSettingsPage' => null] as $c => $_) { if (!class_exists($c, false)) { eval('namespace IMS\\Module\\User\\Auth; final class AdminAuthSettingsPage { const PARENT_SLUG = "x"; }'); } }
foreach (['ExpenseCalculator', 'AdminGasolinePricePage', 'AdminCalcRulesPage'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/Travel/$c.php"; }
eval('namespace IMS\\Module\\User; final class AdminUserListPage { const PARENT_SLUG = "y"; }');
foreach (['ApprovalRouteResolver', 'RouteEditCalculator', 'RouteRepository', 'AdminRoutesPage', 'ApprovalTypeCatalog', 'TypeEditCalculator', 'TypeRepository', 'AdminSettingsPage', 'AdminApprovalsPage'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php"; }
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

foreach (['IMS\\Module\\Travel\\AdminGasolinePricePage', 'IMS\\Module\\Travel\\AdminCalcRulesPage', 'IMS\\Module\\Approval\\AdminRoutesPage', 'IMS\\Module\\Approval\\AdminSettingsPage', 'IMS\\Module\\Approval\\AdminApprovalsPage'] as $class) {
    try {
        $class::render('');   // WordPress がメニューの画面を呼ぶときの形
        $r = 'rendered';
    } catch (RuntimeException $e) {
        $r = $e->getMessage(); // 権限なしで wp_die まで到達 = 型エラーにならずに呼べた
    } catch (TypeError $e) {
        $r = 'TypeError';
    }
    t(basename(str_replace('\\', '/', $class)) . '::render(\'\') が型エラーにならない', $r, 'wp_die');
}
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
