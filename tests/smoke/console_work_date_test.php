<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Timecard/StatusCalculator.php';
require IMS_SMOKE_ROOT . '/src/Module/Timecard/PunchService.php';
use IMS\Module\Timecard\PunchService as P;
use IMS\Module\Timecard\StatusCalculator as S;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A18：日付の切り替え時刻が4時。前日 23:00 に退勤済みで、12/18 3:30 に早出で出勤したい
$now   = strtotime('2026-12-18 03:30:00 UTC');
$shift = P::decide_work_date(S::BREAK_IN, $now, 4, null, 20); // 開いている勤務なし → 境界の規定で前日
t('前提：継続打刻の日付は前日に寄る', $shift, '2026-12-17');
t('前日が退勤済み → 画面は今日（出勤ボタンが押せる）', P::decide_console_date($shift, '2026-12-18', S::AFTER), '2026-12-18');
t('前日に打刻が無い → 画面は今日', P::decide_console_date($shift, '2026-12-18', S::BEFORE), '2026-12-18');

// 前日の勤務がまだ開いているときは、退勤できるよう前日のまま
t('前日が勤務中（閉じ忘れを含む） → 前日のまま', P::decide_console_date('2026-12-17', '2026-12-18', S::WORKING), '2026-12-17');
t('前日が休憩中 → 前日のまま', P::decide_console_date('2026-12-17', '2026-12-18', S::BREAK), '2026-12-17');

// 夜勤：12/17 22:00 出勤、12/18 1:00 はまだ勤務中 → 開いている勤務の日のまま（従来どおり）
$open  = ['work_date' => '2026-12-17', 'clock_in_at' => '2026-12-17 22:00:00'];
$night = P::decide_work_date(S::BREAK_IN, strtotime('2026-12-18 01:00:00 UTC'), 0, $open, 20);
t('夜勤中は前日の勤務のまま', P::decide_console_date($night, '2026-12-18', S::WORKING), '2026-12-17');

// 切り替え時刻を過ぎていれば、もともと今日
t('今日の日付ならそのまま', P::decide_console_date('2026-12-18', '2026-12-18', S::AFTER), '2026-12-18');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
