<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ABSPATH', '/');
$root = dirname(__DIR__, 2);
require "$root/src/Module/User/TravelConditionCalculator.php";
require "$root/src/Module/Travel/ExpenseCalculator.php";
require "$root/src/Module/Travel/TravelConditionPlanner.php";
use IMS\Module\User\TravelConditionCalculator as C;
use IMS\Module\Travel\TravelConditionPlanner as P;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$cur = ['unit_price' => 30.0, 'one_way_km' => 9.0];
$row = fn(int $id, float $p, float $k, string $from) => ['id' => $id, 'unit_price' => $p, 'one_way_km' => $k, 'apply_from' => $from];
$v = fn(array $rows, string $d) => array_values(C::for_date($rows, $cur, $d));
t('履歴が無ければいまの値', $v([], '2026-12-01'), [30.0, 9.0]);
$h = [$row(2, 27, 5, '2026-12-10'), $row(1, 27, 12.4, C::BEGINNING)];
t('使い始める日の前日・当日', [$v($h, '2026-12-09'), $v($h, '2026-12-10')], [[27.0, 12.4], [27.0, 5.0]]);
$h[] = $row(3, 27, 5, '2026-12-05');
t('同じ値を早い日で登録し直せる', [$v($h, '2026-12-04'), $v($h, '2026-12-07')], [[27.0, 12.4], [27.0, 5.0]]);
t('使い始める日より前の履歴が無ければ0', $v([$row(1, 27, 5, '2026-12-10')], '2026-12-01'), [0.0, 0.0]);
t('日付の入力があればその日', C::apply_from('2026-12-10', 0, 5, '2026-12-23'), '2026-12-10');
t('空欄なら今日', C::apply_from('', 12.4, 5, '2026-12-23'), '2026-12-23');
t('距離の初めての登録で空欄なら、はじめから', C::apply_from('', 0, 5, '2026-12-23'), C::BEGINNING);
$e = ['expense_type' => 'commute', 'commute_type' => 'round_trip', 'distance_km' => '24.80', 'is_round_trip' => 0, 'unit_price' => '27.00', 'is_zero_suppressed' => 0];
t('変わらなければ null', P::update_for($e, '27.00', 12.4, 'floor'), null);
t('往復', P::update_for($e, '27.00', 5.0, 'floor'), ['distance_km' => '10.00', 'unit_price' => '27.00', 'amount' => 270]);
t('片道', P::update_for(['commute_type' => 'one_way'] + $e, '27.00', 5.0, 'floor')['amount'], 135);
t('有給の0円は0円のまま', P::update_for(['is_zero_suppressed' => 1] + $e, '30.00', 5.0, 'floor'), ['distance_km' => '10.00', 'unit_price' => '30.00', 'amount' => 0]);
$vh = ['expense_type' => 'vehicle_rental', 'commute_type' => null, 'distance_km' => '8.50', 'is_round_trip' => 1, 'unit_price' => '27.00', 'is_zero_suppressed' => 0];
t('車両借り上げは単価だけ', [P::update_for($vh, '27.00', 5.0, 'floor'), P::update_for($vh, '21.00', 5.0, 'floor')], [null, ['distance_km' => '8.50', 'unit_price' => '21.00', 'amount' => 357]]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
