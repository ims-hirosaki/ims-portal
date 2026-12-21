<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/DateMath.php';
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/OpeningImportCalculator.php';
use IMS\Module\PaidLeave\OpeningImportCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$codes = ['1001' => 2, '1002' => 3];
$start = '2027-03-01';
$check = fn(array $rows, array $existing = []) => C::check($rows, $codes, $start, $existing);
$msg   = fn(array $r) => implode(' ', $r['errors'][0]['messages'] ?? []);

// 09 §5.4 の例
$r = $check([C::COLUMNS, ['1001', '2025/4/1', '3', '5', ''], ['1001', '2026-04-01', '11', '', ''], ['1002', '2026/10/1', '0', '4', '2028/9/30']]);
t('見出しは飛ばし、3行とも取り込める', [count($r['ok']), $r['errors']], [3, []]);
t('有効期限が空なら付与日から2年・端数の時間', $r['ok'][0], ['line' => 2, 'code' => '1001', 'user_id' => 2, 'grant_date' => '2025-04-01', 'expires_on' => '2027-03-31', 'granted_days' => 3.0, 'granted_hours' => 5]);
t('時間だけの行もよい', [$r['ok'][2]['granted_days'], $r['ok'][2]['granted_hours'], $r['ok'][2]['expires_on']], [0.0, 4, '2028-09-30']);
t('見出しが無くてもよい（行番号は1から）', $check([['1001', '2026-04-01', '11']])['ok'][0]['line'], 1);

// エラー
t('社員番号が見つからない', $msg($check([['9999', '2026-04-01', '1']])), '社員番号「9999」の社員が見つかりません。');
t('社員番号が空', $msg($check([['', '2026-04-01', '1']])), '社員番号が空です。');
t('付与日の形', str_contains($msg($check([['1001', '2026.4.1', '1']])), '付与日は'), true);
t('付与日が管理を始めた日より後', str_contains($msg($check([['1001', '2027-03-02', '1']])), '管理を始めた日（2027-03-01）より後'), true);
t('付与日が管理を始めた日と同じはよい', count($check([['1001', '2027-03-01', '1']])['ok']), 1);
t('日数は0.5刻み・0〜40', [$check([['1001', '2026-04-01', '1.5']])['errors'], $check([['1001', '2026-04-01', '1.3']])['errors'] !== [], $check([['1001', '2026-04-01', '41']])['errors'] !== [], $check([['1001', '2026-04-01', '-1']])['errors'] !== []], [[], true, true, true]);
t('時間は0〜23の整数', [$check([['1001', '2026-04-01', '1', '23']])['errors'], $check([['1001', '2026-04-01', '1', '24']])['errors'] !== [], $check([['1001', '2026-04-01', '1', '1.5']])['errors'] !== []], [[], true, true]);
t('日数も時間も0', str_contains($msg($check([['1001', '2026-04-01', '0', '0']])), 'どちらも0'), true);
t('有効期限は付与日から2年以内', [str_contains($msg($check([['1001', '2026-04-01', '1', '', '2028-04-01']])), '2年以内'), $check([['1001', '2026-04-01', '1', '', '2028-03-31']])['errors']], [true, []]);
t('有効期限が付与日より前', str_contains($msg($check([['1001', '2026-04-01', '1', '', '2026-03-31']])), '2年以内'), true);
t('管理を始めた日より前に切れている', str_contains($msg($check([['1001', '2025-03-01', '1']])), 'もう使えない有給'), true);
t('エラーはまとめて出す', count($check([['9999', 'x', 'y', 'z']])['errors'][0]['messages']), 4);

// 重複
t('同じ社員・同じ付与日がファイルに2行', str_contains(implode(' ', $check([['1001', '2026-04-01', '1'], ['1001', '2026/4/1', '2']])['errors'][0]['messages'] ?? []), 'ファイルの中に2つ以上'), true);
t('1行目は取り込み、2行目だけエラー', [count($check([['1001', '2026-04-01', '1'], ['1001', '2026/4/1', '2']])['ok']), $check([['1001', '2026-04-01', '1'], ['1001', '2026/4/1', '2']])['errors'][0]['line']], [1, 2]);
t('すでに取り込み済み', str_contains($msg($check([['1001', '2026-04-01', '1']], ['2|2026-04-01'])), 'すでに取り込んであります'), true);
t('別の社員の同じ日はよい', count($check([['1002', '2026-04-01', '1']], ['2|2026-04-01'])['ok']), 1);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
