<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalTypeCatalog.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalFormDefinition.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/ReceiptRules.php';
use IMS\Module\Attendance\HourlyLeaveRule as R;
use IMS\Module\Approval\ApprovalFormDefinition as D;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A22：1時間単位
t('1時間・2時間・7時間はよい（所定8時間）', [R::error(60, 480), R::error(120, 480), R::error(420, 480)], [null, null, null]);
t('30分・1時間30分は不可', [str_contains((string) R::error(30, 480), '1時間単位'), str_contains((string) R::error(90, 480), '1時間単位')], [true, true]);
t('0分以下は不可', [R::error(0, 480) !== null, R::error(-60, 480) !== null], [true, true]);

// A22：所定労働時間より短く
t('所定8時間：8時間は不可（全日で申請）', R::error(480, 480), '時間休は、1日の所定労働時間（8時間）より短くしてください（最大 7 時間まで）。1日休むときは「全日」で申請してください。');
t('所定8時間：100時間（6000分）も不可', R::error(6000, 480) !== null, true);
t('所定7時間30分：7時間はよい・最大7時間', [R::error(420, 450), R::max_minutes(450), str_contains((string) R::error(480, 450), '7時間30分')], [null, 420, true]);
t('所定6時間：最大5時間', R::max_minutes(360), 300);
t('所定1時間以下：時間休は取れない', [R::max_minutes(60), str_contains((string) R::error(60, 60), '1時間以下のため')], [0, true]);
t('所定が分からないときは単位だけ見る', [R::error(600, null), R::error(90, null) !== null], [null, true]);

// 申請の入力チェック（ApprovalFormDefinition）でも同じルール
$ctx = ['today' => '2026-12-17', 'business_ids' => [1], 'trip_ids' => [], 'scheduled_minutes' => 480];
$h = ['leave_type' => 'hourly', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-24', 'leave_time_start' => '09:00', 'leave_time_end' => '11:00', 'reason' => '通院'];
$v = fn(array $in, array $c = []) => D::validate('paid_leave', $in + $h, true, $c + $ctx);
t('申請：2時間は提出できる', [$v([])['ok'], $v([])['meta']['leave_hours'] ?? null], [true, '2']);
t('申請：1時間30分は終了時刻にエラー', str_contains($v(['leave_time_end' => '10:30'])['errors']['leave_time_end'] ?? '', '1時間単位'), true);
t('申請：所定8時間の人の8時間は不可', str_contains($v(['leave_time_end' => '17:00'])['errors']['leave_time_end'] ?? '', '最大 7 時間まで'), true);
t('申請：0:00〜23:00 も不可', $v(['leave_time_start' => '00:00', 'leave_time_end' => '23:00'])['ok'], false);
t('申請：所定6時間の人は5時間まで', [$v(['leave_time_end' => '14:00'], ['scheduled_minutes' => 360])['ok'], $v(['leave_time_end' => '15:00'], ['scheduled_minutes' => 360])['ok']], [true, false]);
t('申請：下書きでも同じチェック', D::validate('paid_leave', ['leave_time_end' => '10:30'] + $h, false, $ctx)['ok'], false);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
