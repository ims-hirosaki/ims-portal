<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
foreach (['Attendance/AttendanceFlagCalculator', 'Attendance/HolidayCalendar', 'Approval/ApprovalStateMachine', 'Approval/ApprovalTypeCatalog', 'Approval/ApprovalFormDefinition', 'Approval/PaidLeaveCheck', 'Approval/AttendanceRecordCalculator'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/$c.php"; }
use IMS\Module\Approval\AttendanceRecordCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

t('残業の分', C::overtime_minutes('18:00', '20:30'), 150);
t('残業の分：日をまたぐ', C::overtime_minutes('22:00', '01:00'), 180);
t('残業の分：同じ時刻・不正は null', [C::overtime_minutes('18:00', '18:00'), C::overtime_minutes('x', '20:00'), C::overtime_minutes('24:00', '01:00')], [null, null, null]);
t('残業：行が無ければその分', C::add_overtime(null, 120), ['overtime_approved' => 1, 'overtime_approved_minutes' => 120]);
t('残業：未承認の行なら（古い分は無視）その分', C::add_overtime(['overtime_approved' => '0', 'overtime_approved_minutes' => '30'], 60), ['overtime_approved' => 1, 'overtime_approved_minutes' => 60]);
t('残業：承認済みの行なら足す', C::add_overtime(['overtime_approved' => '1', 'overtime_approved_minutes' => '90'], 60), ['overtime_approved' => 1, 'overtime_approved_minutes' => 150]);

t('遅刻の行', C::late_early_line(12, 'late', '10:00'), '[申請番号12] 遅刻（予定 10:00）');
t('早退の行', C::late_early_line(13, 'early', '15:30'), '[申請番号13] 早退（予定 15:30）');
t('メモが空なら1行', C::append_note(null, 12, '[申請番号12] 遅刻（予定 10:00）'), '[申請番号12] 遅刻（予定 10:00）');
t('既存のメモに足す', C::append_note("手書きのメモ", 12, '[申請番号12] 遅刻（予定 10:00）'), "手書きのメモ\n[申請番号12] 遅刻（予定 10:00）");
t('同じ申請番号は置き換え', C::append_note("[申請番号12] 遅刻（予定 09:30）\nメモ", 12, '[申請番号12] 遅刻（予定 10:00）'), "メモ\n[申請番号12] 遅刻（予定 10:00）");
t('申請番号1と12を取り違えない', C::remove_note("[申請番号12] 遅刻（予定 10:00）\n[申請番号1] 早退（予定 15:00）", 1), '[申請番号12] 遅刻（予定 10:00）');
t('消して何も残らなければ null', C::remove_note('[申請番号12] 遅刻（予定 10:00）', 12), null);

$s = json_decode(C::rollback_snapshot('overtime', '2026-12-24', ['overtime_approved' => '1', 'overtime_approved_minutes' => '30', 'note' => 'x'], ['overtime_approved' => 1, 'overtime_approved_minutes' => 150], 120), true);
t('元に戻す記録（行あり）', $s, ['version' => 1, 'type' => 'overtime', 'date' => '2026-12-24', 'existed' => true,
  'previous' => ['overtime_approved' => 1, 'overtime_approved_minutes' => 30, 'note' => 'x'], 'applied' => ['overtime_approved' => 1, 'overtime_approved_minutes' => 150], 'added_minutes' => 120]);
$s = json_decode(C::rollback_snapshot('late_early', '2026-12-24', null, ['note' => 'y'], null), true);
t('元に戻す記録（行なし）', [$s['existed'], $s['previous'], $s['added_minutes']], [false, ['overtime_approved' => 0, 'overtime_approved_minutes' => null, 'note' => null], null]);
t('提出済みのメッセージ', [C::locked_month_message('2026-12'), C::locked_month_message(null)], ['2026年12月度の勤怠はすでに提出されているため、この日の申請は受け付けられません。先に勤怠を差し戻してもらってください。', null]);

// 5l-2 管理者取消で残業を引く
t('取消：残りがあれば承認のまま', C::subtract_overtime(['overtime_approved' => '1', 'overtime_approved_minutes' => '270'], 150), ['overtime_approved' => 1, 'overtime_approved_minutes' => 120]);
t('取消：0になれば承認なし', C::subtract_overtime(['overtime_approved' => '1', 'overtime_approved_minutes' => '120'], 120), ['overtime_approved' => 0, 'overtime_approved_minutes' => null]);
t('取消：書き換えられていれば null', [C::subtract_overtime(null, 60), C::subtract_overtime(['overtime_approved' => '0', 'overtime_approved_minutes' => null], 60), C::subtract_overtime(['overtime_approved' => '1', 'overtime_approved_minutes' => '30'], 60)], [null, null, null]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
