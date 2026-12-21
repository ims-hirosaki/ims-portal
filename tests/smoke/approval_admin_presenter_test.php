<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
foreach (['Attendance/AttendanceFlagCalculator', 'Attendance/HolidayCalendar', 'Approval/ApprovalStateMachine', 'Approval/ApprovalTypeCatalog', 'Approval/ApprovalFormDefinition', 'Approval/PaidLeaveCheck', 'Approval/AttendanceRecordCalculator', 'Approval/ExpenseClaimCalculator', 'Approval/ApprovalAdminPresenter'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/$c.php"; }
use IMS\Module\Approval\ApprovalAdminPresenter as P;
use IMS\Module\Approval\PaidLeaveCheck;
use IMS\Module\Approval\AttendanceRecordCalculator as RC;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

t('フィルタ：指定なし', P::filters([], [1, 2]), ['type_id' => 0, 'status' => '', 'user_id' => 0, 'from' => '', 'to' => '', 'page' => 1]);
t('フィルタ：正しい値', P::filters(['type_id' => '2', 'status' => 'confirmed', 'user_id' => '5', 'from' => '2026-12-01', 'to' => '2026-12-31', 'paged' => '3'], [1, 2]),
  ['type_id' => 2, 'status' => 'confirmed', 'user_id' => 5, 'from' => '2026-12-01', 'to' => '2026-12-31', 'page' => 3]);
t('フィルタ：知らない値は指定なし（下書きも選べない）', P::filters(['type_id' => '9', 'status' => 'draft', 'user_id' => '-1', 'from' => '2026-13-01', 'to' => 'x', 'paged' => '0'], [1, 2]),
  ['type_id' => 0, 'status' => '', 'user_id' => 0, 'from' => '', 'to' => '', 'page' => 1]);
t('フィルタ：期間が逆なら入れ替え', [P::filters(['from' => '2026-12-31', 'to' => '2026-12-01'], [])['from'], P::filters(['from' => '2026-12-31', 'to' => '2026-12-01'], [])['to']], ['2026-12-01', '2026-12-31']);
t('フィルタ：配列が来ても壊れない', P::filters(['status' => ['x'], 'from' => ['y']], [])['status'], '');
t('選べるステータスに下書きは無い', in_array('draft', P::statuses(), true), false);
t('今月の範囲', P::month_range('2026-12-17'), ['from' => '2026-12-01 00:00:00', 'to' => '2027-01-01 00:00:00']);
t('ページ数', [P::total_pages(0), P::total_pages(50), P::total_pages(51)], [1, 1, 2]);
t('連携の印', [P::linkage_label(true, 'confirmed'), P::linkage_label(false, 'confirmed'), P::linkage_label(true, 'pending')], ['勤怠に反映済み', '', '']);
t('時間の表示', [P::minutes_label(90), P::minutes_label(120), P::minutes_label(45)], ['1時間30分', '2時間', '45分']);

t('有給の反映内容', P::snapshot_lines(PaidLeaveCheck::rollback_snapshot('paid_leave', null, ['2027-02-10' => null, '2027-02-11' => ['attendance_flag' => 'none', 'hourly_leave_minutes' => null]])),
  ['2月10日（水）：勤怠を「有給」にしました（前は「フラグなし（通常出勤）」）', '2月11日（木）：勤怠を「有給」にしました（前は「フラグなし（通常出勤）」）']);
t('時間休の反映内容', P::snapshot_lines(PaidLeaveCheck::rollback_snapshot('hourly_leave', 90, ['2027-02-16' => null])), ['2月16日（火）：勤怠を「時間休（1時間30分）」にしました（前は「フラグなし（通常出勤）」）']);
t('残業の反映内容', P::snapshot_lines(RC::rollback_snapshot('overtime', '2027-03-22', ['overtime_approved' => 1, 'overtime_approved_minutes' => 120, 'note' => null], ['overtime_approved' => 1, 'overtime_approved_minutes' => 270], 150)),
  ['3月22日（月）：残業の承認を記録しました（2時間30分。この日の合計 4時間30分）']);
t('遅刻の反映内容', P::snapshot_lines(RC::rollback_snapshot('late_early', '2027-03-23', null, ['note' => "メモ\n[申請番号17] 遅刻（予定 10:00）"], null)),
  ['3月23日（火）：勤怠のメモに「[申請番号17] 遅刻（予定 10:00）」を書きました']);
t('記録が無い・壊れていれば空', [P::snapshot_lines(null), P::snapshot_lines('x'), P::snapshot_lines('{"type":"business_trip"}')], [[], [], []]);

// 5l-2
t('連携の印：取消', [P::linkage_label(true, 'cancelled'), P::linkage_label(false, 'cancelled')], ['勤怠を元に戻し済み', '']);
t('取消で戻す内容：有給', count(P::cancel_effects('{"type":"paid_leave"}')), 3);
t('取消で戻す内容：残業・遅刻早退', [P::cancel_effects('{"type":"overtime"}'), P::cancel_effects('{"type":"late_early"}')], [['勤怠の残業の承認の記録から、この申請の時間を引きます'], ['勤怠のメモから、この申請の行を消します']]);
t('取消で戻す内容：記録なし', [P::cancel_effects(null), P::cancel_effects('x'), P::cancel_effects('{"type":"business_trip"}')], [[], [], []]);
// 5m-2 経費の記録
$ec = \IMS\Module\Approval\ExpenseClaimCalculator::rollback_snapshot(7, ['claim_type' => 'expense', 'business_id' => 2, 'amount' => 3300], '2027-02');
t('経費の記録の反映内容', P::snapshot_lines($ec), ['2027年2月度の事業別の経費として 3,300円を記録しました']);
t('出張手当の反映内容', P::snapshot_lines(\IMS\Module\Approval\ExpenseClaimCalculator::rollback_snapshot(8, ['claim_type' => 'trip_allowance', 'business_id' => 1, 'amount' => 12000], '2027-01')), ['2027年1月度の事業別の出張手当として 12,000円を記録しました']);
t('経費の連携の印', [P::linkage_label(true, 'confirmed', 'expense'), P::linkage_label(true, 'cancelled', 'trip_allowance'), P::linkage_label(true, 'confirmed', 'paid_leave')], ['経費に記録済み', '経費の記録を取消済み', '勤怠に反映済み']);
t('詳細の見出し', [P::linkage_heading('expense'), P::linkage_heading('overtime')], ['経費への記録', '勤怠への反映']);
t('取消で戻す内容：経費', P::cancel_effects($ec), ['事業別の経費の記録を「取消」にします（記録そのものは消さずに残します）']);
t('取消で勤怠の状態を見る種類か', [P::cancel_checks_attendance($ec), P::cancel_checks_attendance('{"type":"overtime"}'), P::cancel_checks_attendance(null)], [false, true, false]);
// 5n 打刻とのずれの印
t('ずれの印：決裁完了でずれありだけ', [P::divergence_label(['divergent' => true], 'confirmed'), P::divergence_label(['divergent' => false], 'confirmed'), P::divergence_label(['divergent' => true], 'pending'), P::divergence_label(['divergent' => true], 'cancelled'), P::divergence_label(null, 'confirmed')], ['⚠ 打刻とずれあり', '', '', '', '']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
