<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['DateMath', 'PaidLeaveSettings', 'GrantScheduleCalculator', 'GrantDaysCalculator', 'OpeningImportCalculator', 'GrantEditRule', 'GrantRepository', 'DueGrantCalculator', 'LeaveUsage', 'BalanceCalculator', 'FiveDayObligationCalculator', 'HourlyAllowanceCalculator', 'EmployeeLeaveStatus', 'StaffLeaveSummary'] as $c) {
    require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/' . $c . '.php';
}
use IMS\Module\PaidLeave\EmployeeLeaveStatus as S;
use IMS\Module\PaidLeave\StaffLeaveSummary as V;
use IMS\Module\PaidLeave\DueGrantCalculator as D;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$set    = ['grant_mode' => 'uniform', 'uniform_month' => 4, 'uniform_day' => 1, 'notice_after_months' => 9, 'start_date' => '2026-04-01'];
$terms  = ['hire_date' => '2025-10-01', 'weekly_work_days' => '5', 'annual_work_days' => '', 'end_date' => ''];
$grants = [
    ['id' => 1, 'grant_type' => 'opening', 'grant_date' => '2025-04-01', 'expires_on' => '2027-03-31', 'granted_days' => '3.0', 'granted_hours' => '2', 'voided_at' => null],
    ['id' => 2, 'grant_type' => 'statutory', 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => '10.0', 'granted_hours' => '0', 'voided_at' => null],
    ['id' => 3, 'grant_type' => 'extra', 'grant_date' => '2026-05-01', 'expires_on' => '2028-04-30', 'granted_days' => '5.0', 'granted_hours' => '0', 'voided_at' => '2026-05-02 10:00:00'],
];
$rows = [
    ['work_date' => '2026-04-10', 'attendance_flag' => 'paid_leave', 'hourly_leave_minutes' => 0],
    ['work_date' => '2026-05-11', 'attendance_flag' => 'half_day_am', 'hourly_leave_minutes' => 0],
    ['work_date' => '2026-06-01', 'attendance_flag' => 'hourly_leave', 'hourly_leave_minutes' => 90],
    ['work_date' => '2027-02-01', 'attendance_flag' => 'paid_leave', 'hourly_leave_minutes' => 0],
];
$status = fn(string $today, array $g = null, array $tm = null) => S::build($g ?? $grants, $rows, $set, $today, 480, ($tm ?? $terms)['end_date']) + ['grants' => $g ?? $grants, 'terms' => $tm ?? $terms];
$view   = fn(string $today, array $g = null, array $tm = null) => V::build($status($today, $g, $tm), $set, D::due($tm ?? $terms, 8, $set, $g ?? $grants, $today), $today);

$v = $view('2026-12-21');
t('始まっている', $v['started'], true);
t('残日数・先の予定', [$v['remaining'], $v['negative'], $v['scheduled']], ['11.5日', false, '1日']);
t('有効期限', $v['expiry'], ['date' => '2027-03-31', 'amount' => '1.5日']);
t('次の付与（見込み・日付だけ）', [$v['next_grant'], $v['pending']], ['2027-04-01', []]);
t('年5日：まだ（お知らせ前）', $v['five'], ['state' => 'todo', 'required' => '5', 'taken' => '1.5', 'shortfall' => '3.5', 'end' => '2027-03-31']);
t('時間休', $v['hourly'], ['remaining' => 38, 'limit' => 40]);
t('付与の履歴は新しい順・取り消しは出さない', array_map(fn($g) => [$g['date'], $g['type'], $g['amount'], $g['expires_on']], $v['grants']), [['2026-04-01', '法定の付与', '10日', '2028-03-31'], ['2025-04-01', '移行時の残日数', '3日と2時間', '2027-03-31']]);
t('取得の履歴は新しい順・先の日付は予定', array_map(fn($u) => [$u['date'], $u['label'], $u['scheduled']], $v['usages']), [['2027-02-01', '全日', true], ['2026-06-01', '時間休（2時間）', false], ['2026-05-11', '半日', false], ['2026-04-10', '全日', false]]);
t('9か月を過ぎたらお知らせ', $view('2027-01-05')['five']['state'], 'notice');

// 付与日が来て、人事担当者の確認待ち
$v2 = $view('2027-04-02');
t('確認待ちの付与', [$v2['pending'], $v2['next_grant']], [['2027-04-01'], '2028-04-01']);
t('付与しなかった記録は「付与なし」・期限なし', array_map(fn($g) => [$g['amount'], $g['expires_on']], array_slice($view('2027-04-02', array_merge($grants, [['id' => 4, 'grant_type' => 'statutory', 'grant_date' => '2027-04-01', 'expires_on' => '2029-03-31', 'granted_days' => '0.0', 'granted_hours' => '0', 'voided_at' => null]]))['grants'], 0, 1)), [['付与なし', '']]);
t('退職日より後の付与は見込まない', $view('2026-12-21', null, ['end_date' => '2027-03-31'] + $terms)['next_grant'], null);

// 管理が始まっていない
$none = ['hire_date' => ''] + $terms;
t('入社日も付与も無い人', $view('2026-12-21', [], $none)['started'], false);
t('管理を始めた日が無い', V::build($status('2026-12-21'), ['start_date' => ''] + $set, [], '2026-12-21')['started'], false);

// タイルのバッジ
t('バッジ：残日数・グレー', V::tile_badge($status('2026-12-21')), ['text' => '残11.5日', 'tone' => 'neutral']);
t('バッジ：お知らせ中は金', V::tile_badge($status('2027-01-05'))['tone'], 'warning');
t('バッジ：付与が無い人は出さない', V::tile_badge($status('2026-12-21', [])), null);
t('バッジ：取り消しだけの人も出さない', V::tile_badge($status('2026-12-21', [$grants[2]])), null);
$minus = [['id' => 9, 'grant_type' => 'statutory', 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => '1.0', 'granted_hours' => '0', 'voided_at' => null]];
t('バッジ：マイナスは金', V::tile_badge($status('2026-12-21', $minus)), ['text' => '残−6時間', 'tone' => 'warning']); // 1日 − 1日 − 半日 − 2時間
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
