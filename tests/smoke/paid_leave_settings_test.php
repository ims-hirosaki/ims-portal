<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/'); $OPT = [];
function get_option($k, $d = false) { global $OPT; return array_key_exists($k, $OPT) ? $OPT[$k] : $d; }
function update_option($k, $v, $a = null) { global $OPT; $OPT[$k] = $v; return true; }
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/PaidLeaveSettings.php';
use IMS\Module\PaidLeave\PaidLeaveSettings as S;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// 初期値（09 §3.1・§9 #1 #10）
$def = ['grant_mode' => 'uniform', 'uniform_month' => 4, 'uniform_day' => 1, 'notice_after_months' => 9, 'start_date' => ''];
t('未保存は初期値（全員そろえる・4月1日・9か月後）', S::get(), $def);
$OPT[S::OPTION] = 'x'; t('壊れた値は初期値', S::get(), $def);
$OPT[S::OPTION] = ['grant_mode' => 'zzz', 'uniform_month' => 2, 'uniform_day' => 30, 'notice_after_months' => 12, 'start_date' => '2026-13-01'];
t('おかしな項目だけ初期値に戻す', S::get(), $def);
$OPT[S::OPTION] = ['grant_mode' => 'hire_date']; t('一部だけ保存されていれば残りは初期値', S::get()['grant_mode'] . '/' . S::get()['uniform_month'], 'hire_date/4');

// 保存
$ok = ['grant_mode' => 'hire_date', 'uniform_month' => '10', 'uniform_day' => '1', 'notice_after_months' => '6', 'start_date' => '2027-04-01'];
t('正しい入力は保存する', [S::save($ok), S::get()], [[], ['grant_mode' => 'hire_date', 'uniform_month' => 10, 'uniform_day' => 1, 'notice_after_months' => 6, 'start_date' => '2027-04-01']]);
t('管理を始めた日は空欄でもよい', [S::save(['start_date' => ''] + $ok), S::get()['start_date']], [[], '']);

$before = S::get();
$e = S::save(['uniform_month' => '4', 'uniform_day' => '31'] + $ok);
t('4月31日は不可・何も保存しない', [count($e), S::get()], [1, $before]);
t('2月29日は不可・2月28日はよい', [S::validate(['uniform_month' => '2', 'uniform_day' => '29'] + $ok)['errors'] !== [], S::validate(['uniform_month' => '2', 'uniform_day' => '28'] + $ok)['errors']], [true, []]);
t('付与日の決め方が無い', S::validate(['grant_mode' => ''] + $ok)['errors'], ['付与日の決め方を選んでください。']);
t('お知らせは1〜11か月後', [S::validate(['notice_after_months' => '0'] + $ok)['errors'] !== [], S::validate(['notice_after_months' => '12'] + $ok)['errors'] !== [], S::validate(['notice_after_months' => '11'] + $ok)['errors']], [true, true, []]);
t('管理を始めた日の形', S::validate(['start_date' => '2027/4/1'] + $ok)['errors'], ['管理を始めた日は「2026-04-01」の形で入力してください（「2027/4/1」）。']);
t('エラーが複数ならすべて返す', count(S::validate(['grant_mode' => 'x', 'uniform_day' => '99', 'notice_after_months' => 'a', 'start_date' => 'b'] + $ok)['errors']), 4);
t('月ごとの日数', [S::days_in_month(2), S::days_in_month(4), S::days_in_month(12)], [28, 30, 31]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
