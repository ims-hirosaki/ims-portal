<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ABSPATH', '/');
require dirname(__DIR__, 2) . '/src/Module/Attendance/SubmissionPeriodRule.php';
use IMS\Module\Attendance\SubmissionPeriodRule as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$E = '2026-12-31';
$early = '対象期間（12月31日まで）が終わっていないため、まだ提出できません。12月31日の退勤のあとから提出できます（12月31日がお休みの方は、翌日から提出できます）。';
$working = 'まだ退勤していない勤務があるため、提出できません。退勤のあとに提出してください。';
t('期間の途中', R::error('2026-12-23', $E, false, false), $early);
t('期間の途中（今日の退勤が済んでいても）', R::error('2026-12-30', $E, false, false), $early);
t('先の月', R::error('2026-11-15', $E, false, false), $early);
t('最終日・まだ打刻なし', R::error($E, $E, false, false), $early);
t('最終日・勤務中', R::error($E, $E, false, true), $early);
t('最終日・退勤済み', R::error($E, $E, true, false), null);
t('翌日', R::error('2027-01-01', $E, false, false), null);
t('翌日・最終日からの夜勤が続いている', R::error('2027-01-01', $E, false, true), $working);
t('ずっと後', R::error('2027-02-10', $E, false, false), null);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
