<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5m-2 経費精算・出張手当の事業別経費の記録（ExpenseClaimCalculator）：対象の種類・月度を決める日・読めない入力・元に戻す記録
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['ApprovalTypeCatalog', 'ExpenseClaimCalculator'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ExpenseClaimCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

t('対象は経費精算と出張手当だけ', [C::is_target('expense'), C::is_target('trip_allowance'), C::is_target('business_trip'), C::is_target('paid_leave'), C::is_target('custom_1')], [true, true, false, false, false]);
t('対象外は null', C::claim('business_trip', ['estimated_cost' => '5000']), null);
t('経費精算：発生日で月度を決める', C::claim('expense', ['expense_date' => '2027-01-20', 'amount' => '3300', 'business_id' => '2', 'payee' => 'x']),
  ['ok' => true, 'claim_type' => 'expense', 'business_id' => 2, 'amount' => 3300, 'date' => '2027-01-20']);
t('出張手当：対象期間の終了日で月度を決める', C::claim('trip_allowance', ['period_start' => '2027-01-30', 'period_end' => '2027-02-02', 'allowance_amount' => '12000', 'business_id' => '1']),
  ['ok' => true, 'claim_type' => 'trip_allowance', 'business_id' => 1, 'amount' => 12000, 'date' => '2027-02-02']);
t('事業が読めない', C::claim('expense', ['expense_date' => '2027-01-20', 'amount' => '1', 'business_id' => '']), ['ok' => false, 'message' => '申請内容（紐付け事業）が読み取れないため、経費に記録できません。管理者に連絡してください。']);
t('金額が読めない', C::claim('expense', ['expense_date' => '2027-01-20', 'amount' => '-5', 'business_id' => '1'])['ok'], false);
t('日付が読めない', [C::claim('expense', ['expense_date' => '2027-02-30', 'amount' => '1', 'business_id' => '1'])['ok'], C::claim('trip_allowance', ['allowance_amount' => '1', 'business_id' => '1'])['ok']], [false, false]);
t('元に戻す記録', json_decode(C::rollback_snapshot(7, ['claim_type' => 'expense', 'business_id' => 2, 'amount' => 3300], '2027-02'), true),
  ['version' => 1, 'type' => 'expense_claim', 'claim_id' => 7, 'claim_type' => 'expense', 'business_id' => 2, 'amount' => 3300, 'target_year_month' => '2027-02']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
