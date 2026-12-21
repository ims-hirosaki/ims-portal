<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Attendance/AttendanceFlagCalculator.php';
use IMS\Module\Attendance\AttendanceFlagCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A3：打刻が揃っていない日の再計算
$m = ['actual_minutes' => 480, 'overtime_legal_min' => 0, 'overtime_illegal_min' => 0, 'late_night_minutes' => 0];
t('計算できた日はそのまま保存', C::metrics_to_save($m, true), $m);
t('計算できた新しい日もそのまま保存', C::metrics_to_save($m, false), $m);
t('打刻を取り消して欠けた日（保存済み）→ 空にして保存', C::metrics_to_save(null, true),
    ['actual_minutes' => null, 'overtime_legal_min' => null, 'overtime_illegal_min' => null, 'late_night_minutes' => null]);
t('勤務中でまだ記録の無い日 → 何もしない', C::metrics_to_save(null, false), null);

// 実際の流れ：フラグなし・打刻なし（取り消し済み）は apply() が null
t('フラグなしで打刻が揃っていない日は null', C::apply(C::NONE, 480, null, null), null);
t('…保存済みなら空にする', C::metrics_to_save(C::apply(C::NONE, 480, null, null), true), C::EMPTY_METRICS);
t('休日出勤フラグで打刻が欠けた日も空にする', C::metrics_to_save(C::apply(C::HOLIDAY_WORK, 480, null, null), true), C::EMPTY_METRICS);
t('有給の日は打刻が無くても所定時間のまま', C::metrics_to_save(C::apply(C::PAID_LEAVE, 480, null, null), true)['actual_minutes'], 480);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
