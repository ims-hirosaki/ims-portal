<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
date_default_timezone_set('UTC'); // WordPress と同じ（サイトの時刻を UTC として扱う）
require IMS_SMOKE_ROOT . '/src/Module/Timecard/PunchDatetimeRange.php';
use IMS\Module\Timecard\PunchDatetimeRange as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$ts = fn(string $s) => strtotime($s);
$now = $ts('2026-12-18 15:00:00');

// A6：対象日 0:00 〜 翌日 12:00、かつ今より前
t('当日の退勤 18:00', R::error('2026-12-10', $ts('2026-12-10 18:00:00'), $now), null);
t('当日 0:00 ちょうど', R::error('2026-12-10', $ts('2026-12-10 00:00:00'), $now), null);
t('夜勤明けの退勤 翌日 9:05', R::error('2026-12-10', $ts('2026-12-11 09:05:00'), $now), null);
t('翌日 12:00 ちょうどまで', R::error('2026-12-10', $ts('2026-12-11 12:00:00'), $now), null);
t('翌日 12:01 は範囲外', R::error('2026-12-10', $ts('2026-12-11 12:01:00'), $now), 'out_of_range');
t('日付を翌日に打ち間違え（12/11 18:00）', R::error('2026-12-10', $ts('2026-12-11 18:00:00'), $now), 'out_of_range');
t('前の日（12/9 23:00）', R::error('2026-12-10', $ts('2026-12-09 23:00:00'), $now), 'out_of_range');
t('先の日の出勤（12/25）', R::error('2026-12-25', $ts('2026-12-25 09:00:00'), $now), 'future');
t('勤務中に今日の退勤 23:59 を先に入れる', R::error('2026-12-18', $ts('2026-12-18 23:59:00'), $now), 'future');
t('今ちょうどは入れられる', R::error('2026-12-18', $now, $now), null);
t('日付が不正', R::error('2026/12/10', $ts('2026-12-10 09:00:00'), $now), 'out_of_range');
t('境界が正午より遅いとき（14時）は翌日 14:00 まで', R::error('2026-12-10', $ts('2026-12-11 13:30:00'), $now, 14), null);
t('境界が正午より早いときは翌日 12:00 のまま', R::error('2026-12-10', $ts('2026-12-11 12:30:00'), $now, 4), 'out_of_range');
t('月またぎ（11/30 → 12/1 9:00）', R::error('2026-11-30', $ts('2026-12-01 09:00:00'), $now), null);
t('入力欄の上限：既定は 12 時', R::limit_hour(0), 12);
t('入力欄の上限：境界 14 時なら 14 時', R::limit_hour(14), 14);
t('入力欄の上限：範囲外の値は 23 で止める', R::limit_hour(30), 23);

t('文言：範囲を示す', R::message('out_of_range', '2026-12-10'), '12/10 の打刻として入れられるのは、12/10 0:00 から 12/11 12:00 までです。日付をご確認ください。');
t('文言：未来', R::message('future', '2026-12-25'), 'まだ来ていない日時は入れられません。日時をご確認ください。');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
