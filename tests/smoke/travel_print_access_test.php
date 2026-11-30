<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
// 実機で見つかった不具合の回帰テスト：approver は勤務表の確認で交通費の印刷ボタンが見えるのに、
// wp-admin の限定開放（ims_wp_admin_limited_access）に処理が入っておらず、押すとポータルへ戻されていた。
class WP_User { public $caps; function __construct(array $c) { $this->caps = $c; } function has_cap($c) { return in_array($c, $this->caps, true); } }
function add_action(...$a) {} function add_filter(...$a) {}
foreach (['MonthlySummaryCalculator'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/Attendance/$c.php"; }
// TravelPrintPage が読み込む他クラスは、このテストでは使わない
foreach (['MonthlySummaryRepository', 'MonthlySummaryService', 'BusinessRepository', 'SalaryCycleSettings'] as $c) { if (!class_exists("IMS\\Module\\Attendance\\$c", false)) { eval("namespace IMS\\Module\\Attendance; final class $c {}"); } }
eval('namespace IMS\\Module\\User; final class EmployeeRepository {}');
foreach (['ExpenseCalculator', 'TravelPrintPage'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/Travel/$c.php"; }
use IMS\Module\Travel\TravelPrintPage as P;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$base = ['pages' => ['x'], 'actions' => ['ims_monthly_check_approve']];
t('approver：交通費の印刷を許可（既存の許可は残る）', P::limited_access($base, new WP_User(['ims_approve'])), ['pages' => ['x'], 'actions' => ['ims_monthly_check_approve', 'ims_travel_print']]);
t('承認の権限が無い人：何も足さない', P::limited_access($base, new WP_User(['ims_use_portal'])), $base);
t('空の許可に足せる', P::limited_access(['pages' => [], 'actions' => []], new WP_User(['ims_approve']))['actions'], ['ims_travel_print']);
t('許可するのは処理だけ（画面は足さない）', P::limited_access($base, new WP_User(['ims_approve']))['pages'], ['x']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
