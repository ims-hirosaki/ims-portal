<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/DateMath.php';
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/OpeningImportCalculator.php';
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/GrantEditRule.php';
use IMS\Module\PaidLeave\GrantEditRule as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$start = '2026-04-01'; $today = '2026-12-21';
$x = fn(array $in) => R::validate_extra($in + ['grant_date' => '2027-01-15', 'granted_days' => '2', 'expires_on' => '', 'note' => '創立記念'], $start, $today);
$err = fn(array $in) => implode(' ', $x($in)['errors']);

// 追加付与
t('正しい入力・有効期限は2年の前日', $x([]), ['values' => ['grant_date' => '2027-01-15', 'expires_on' => '2029-01-14', 'granted_days' => 2.0, 'note' => '創立記念'], 'errors' => []]);
t('2026/4/1 の形もよい・管理を始めた日と同じはよい', $x(['grant_date' => '2026/4/1'])['values']['grant_date'], '2026-04-01');
t('有効期限を短くできる', $x(['expires_on' => '2027-12-31'])['values']['expires_on'], '2027-12-31');
t('有効期限の初期値（うるう日）', R::default_expiry('2028-02-29'), '2030-02-27');
t('管理を始めた日が無い', R::validate_extra([], '', $today)['errors'], ['先に「設定」で管理を始めた日を入れてください。']);
t('付与日が空', str_contains($err(['grant_date' => '']), '付与日を入れて'), true);
t('付与日の形', str_contains($err(['grant_date' => '2027.1.15']), '「2027-04-01」の形'), true);
t('付与日が管理を始めた日より前', str_contains($err(['grant_date' => '2026-03-31']), '残日数の取り込み'), true);
t('付与日は1年先まで', [str_contains($err(['grant_date' => '2027-12-22']), '1年先まで'), $x(['grant_date' => '2027-12-21'])['errors']], [true, []]);
t('日数は0.5刻み・0.5〜40', [$x(['granted_days' => '0.5'])['errors'], $x(['granted_days' => '40'])['errors'], $x(['granted_days' => '0'])['errors'] !== [], $x(['granted_days' => '0.3'])['errors'] !== [], $x(['granted_days' => '40.5'])['errors'] !== [], $x(['granted_days' => '-1'])['errors'] !== [], $x(['granted_days' => ''])['errors'] !== []], [[], [], true, true, true, true, true]);
t('有効期限は付与日から2年以内', [str_contains($err(['expires_on' => '2029-01-15']), '2029-01-14 まで'), str_contains($err(['expires_on' => '2027-01-14']), '2年以内'), $x(['expires_on' => '2027-01-15'])['errors']], [true, true, []]);
t('有効期限の形', str_contains($err(['expires_on' => 'あした']), '「2029-03-31」の形'), true);
t('名目は必須・100文字まで', [str_contains($err(['note' => '  ']), '名目'), $x(['note' => str_repeat('あ', 100)])['errors'], str_contains($err(['note' => str_repeat('あ', 101)]), '100 文字')], [true, [], true]);
t('エラーはまとめて出す', count($x(['grant_date' => 'x', 'granted_days' => 'y', 'note' => ''])['errors']), 3);

// 取消
t('取消：正しい', R::validate_void(['id' => 1, 'voided_at' => null], '入れ間違い'), []);
t('取消：見つからない', R::validate_void(null, 'x'), ['取り消す付与が見つかりません。']);
t('取消：取り消し済み', R::validate_void(['voided_at' => '2026-12-01 00:00:00'], 'x'), ['この付与は、すでに取り消してあります。']);
t('取消：理由は必須', R::validate_void(['voided_at' => null], ' '), ['取り消す理由を入れてください。']);
t('取消：理由は100文字まで', R::validate_void(['voided_at' => null], str_repeat('a', 101)) !== [], true);

// 管理を始めた日の変更
t('付与が無ければ変えられる', R::start_date_change_error('2026-04-01', '2026-05-01', 0), null);
t('同じ日なら付与があってもよい', R::start_date_change_error('2026-04-01', '2026-04-01', 3), null);
t('付与があれば変えられない', str_contains((string) R::start_date_change_error('2026-04-01', '2026-05-01', 3), '3 件'), true);
t('付与があれば空にもできない', R::start_date_change_error('2026-04-01', '', 1) !== null, true);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
