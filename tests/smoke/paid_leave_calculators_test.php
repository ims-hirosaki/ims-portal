<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['PaidLeaveSettings', 'DateMath', 'GrantScheduleCalculator', 'GrantDaysCalculator', 'LeaveUsage', 'BalanceCalculator', 'FiveDayObligationCalculator', 'HourlyAllowanceCalculator'] as $c) {
    require IMS_SMOKE_ROOT . "/src/Module/PaidLeave/$c.php";
}
use IMS\Module\PaidLeave\DateMath as DM;
use IMS\Module\PaidLeave\GrantScheduleCalculator as GS;
use IMS\Module\PaidLeave\GrantDaysCalculator as GD;
use IMS\Module\PaidLeave\LeaveUsage as LU;
use IMS\Module\PaidLeave\BalanceCalculator as B;
use IMS\Module\PaidLeave\FiveDayObligationCalculator as F;
use IMS\Module\PaidLeave\HourlyAllowanceCalculator as H;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// ── 日付 ──
t('6か月後（同じ日）', DM::add_months('2026-07-01', 6), '2027-01-01');
t('8月31日入社の6か月後は2月末日（09 §3.1）', [DM::add_months('2026-08-31', 6), DM::add_months('2027-08-31', 6)], ['2027-02-28', '2028-02-29']);
t('2月29日の1年後は2月28日', DM::add_years('2028-02-29', 1), '2029-02-28');
t('1年の期間の最後の日', [DM::year_end('2027-04-01'), DM::year_end('2027-01-01')], ['2028-03-31', '2027-12-31']);
t('月数（端数は切り上げ）', [DM::months_ceil('2027-01-01', '2028-04-01'), DM::months_ceil('2027-04-02', '2029-04-01'), DM::months_ceil('2027-01-01', '2027-01-02')], [15, 24, 1]);

// ── 付与日の並び（09 §3.1） ──
$uniform = ['grant_mode' => 'uniform', 'uniform_month' => 4, 'uniform_day' => 1];
$hire    = ['grant_mode' => 'hire_date', 'uniform_month' => 4, 'uniform_day' => 1];
t('全員そろえる：7月1日入社（09 §3.1 の例）', GS::schedule('2026-07-01', $uniform, '2029-04-01'), [
    ['date' => '2027-01-01', 'stage' => 0], ['date' => '2027-04-01', 'stage' => 1], ['date' => '2028-04-01', 'stage' => 2], ['date' => '2029-04-01', 'stage' => 3],
]);
t('全員そろえる：10月1日入社は初回がちょうど4月1日 → 2回目は翌年', array_column(GS::schedule('2026-10-01', $uniform, '2028-04-01'), 'date'), ['2027-04-01', '2028-04-01']);
t('全員そろえる：4月1日入社 → 10月1日・翌年4月1日', array_column(GS::schedule('2026-04-01', $uniform, '2027-12-31'), 'date'), ['2026-10-01', '2027-04-01']);
t('入社日ごと：初回から1年ごと', GS::schedule('2026-07-01', $hire, '2029-01-01'), [
    ['date' => '2027-01-01', 'stage' => 0], ['date' => '2028-01-01', 'stage' => 1], ['date' => '2029-01-01', 'stage' => 2],
]);
t('段階は6（6.5年以上）で止まる', array_column(GS::schedule('2010-04-01', $hire, '2020-01-01'), 'stage'), [0, 1, 2, 3, 4, 5, 6, 6, 6, 6]);
t('まだ6か月たたない', GS::schedule('2026-12-01', $uniform, '2027-01-01'), []);
t('次の付与（当日を含む）', [GS::next_on_or_after('2026-07-01', $uniform, '2027-01-02'), GS::next_on_or_after('2026-07-01', $uniform, '2027-04-01')], [['date' => '2027-04-01', 'stage' => 1], ['date' => '2027-04-01', 'stage' => 1]]);
t('そろえる日：10月1日に設定', array_column(GS::schedule('2026-07-01', ['grant_mode' => 'uniform', 'uniform_month' => 10, 'uniform_day' => 1], '2028-10-01'), 'date'), ['2027-01-01', '2027-10-01', '2028-10-01']);

// ── 付与日数（09 §2.1） ──
t('週5日・8時間：通常', array_map(fn($s) => GD::days($s, 5, null, 8.0)['days'], range(0, 6)), [10, 11, 12, 14, 16, 18, 20]);
t('週4日・6時間（24時間）：比例付与', array_map(fn($s) => GD::days($s, 4, null, 6.0)['days'], range(0, 6)), [7, 8, 9, 10, 12, 13, 15]);
t('週4日・8時間（32時間）：30時間以上なので通常', GD::days(0, 4, null, 8.0), ['days' => 10, 'proportional' => false, 'weekly_days_row' => null, 'weekly_hours' => 32.0]);
t('週4日・7.5時間（ちょうど30時間）：通常', GD::days(0, 4, null, 7.5)['days'], 10);
t('週3日・2日・1日', [GD::days(1, 3, null, 8.0)['days'], GD::days(6, 2, null, 8.0)['days'], GD::days(2, 1, null, 4.0)['days']], [6, 7, 2]);
t('週5日・5時間（25時間）でも週5日なら通常', GD::days(0, 5, null, 5.0)['days'], 10);
t('年間の日数を優先：150日は週3日の行', GD::days(3, 5, 150, 8.0), ['days' => 8, 'proportional' => true, 'weekly_days_row' => 3, 'weekly_hours' => null]);
t('年間の日数：216日は週4日の行・217日は通常', [GD::days(0, null, 216, 8.0)['days'], GD::days(0, null, 217, 8.0)['days']], [7, 10]);
t('年間の日数：48日は週1日の行・47日は付与なし', [GD::days(0, null, 48, 8.0)['days'], GD::days(0, null, 47, 8.0)['days']], [1, 0]);
t('週・年間とも未登録は決められない', GD::days(0, null, null, 8.0), null);

// ── 取得（09 §4.2） ──
$rows = [
    ['work_date' => '2027-05-10', 'attendance_flag' => 'paid_leave'],
    ['work_date' => '2027-03-01', 'attendance_flag' => 'half_day_am'],
    ['work_date' => '2027-05-11', 'attendance_flag' => 'hourly_leave', 'hourly_leave_minutes' => 120],
    ['work_date' => '2027-05-12', 'attendance_flag' => 'holiday_work'],
    ['work_date' => '2027-01-05', 'attendance_flag' => 'paid_leave'],
];
t('勤怠の行から取得（管理を始めた日より前は数えない・古い順）', LU::from_attendance_rows($rows, '2027-02-01'), [
    ['date' => '2027-03-01', 'kind' => 'half', 'hours' => 0],
    ['date' => '2027-05-10', 'kind' => 'full', 'hours' => 0],
    ['date' => '2027-05-11', 'kind' => 'hourly', 'hours' => 2],
]);
t('管理を始めた日が無ければ全部', count(LU::from_attendance_rows($rows, '')), 4);

// ── 残日数（09 §4.2・§4.3）。1日8時間 ──
$g = fn(int $id, string $d, float $days, string $type = 'statutory', int $hours = 0) => ['id' => $id, 'grant_type' => $type, 'grant_date' => $d, 'expires_on' => DM::add_days(DM::add_years($d, 2), -1), 'granted_days' => $days, 'granted_hours' => $hours];
$u = fn(string $d, string $k = 'full', int $h = 0) => ['date' => $d, 'kind' => $k, 'hours' => $h];
$r = B::calculate([$g(1, '2027-01-01', 10)], [$u('2027-02-01'), $u('2027-02-02', 'half'), $u('2027-02-03', 'hourly', 3)], '2027-03-01', 8);
t('10日 − 全日・半日・3時間 ＝ 8日と1時間', [B::label($r['remaining'], 8), $r['used']], ['8日と1時間', 16 + 8 + 6]); // 単位は30分：全日16・半日8・3時間6
t('有効期限の前日までに使った分', [$r['grants'][0]['used'], $r['grants'][0]['status'], $r['next_expiry']['date']], [30, 'active', '2028-12-31']);
t('先の取得（基準日より後）は使わず予定として出す', B::calculate([$g(1, '2027-01-01', 10)], [$u('2027-04-01')], '2027-03-01', 8)['scheduled'], 16);

// 繰越分（有効期限が早い付与）から使う
$two = [$g(1, '2027-01-01', 10), $g(2, '2028-01-01', 11)];
$r = B::calculate($two, [$u('2028-02-01'), $u('2028-02-02')], '2028-03-01', 8);
t('繰越分から使う', [$r['grants'][0]['used'], $r['grants'][1]['used'], B::label($r['remaining'], 8)], [32, 0, '19日']);
// 期限切れ
$r = B::calculate($two, [$u('2028-02-01')], '2029-01-01', 8);
t('2年で消える（9日分）', [B::label($r['expired'], 8), $r['grants'][0]['status'], B::label($r['remaining'], 8)], ['9日', 'expired', '11日']);
$r = B::calculate($two, [], '2028-12-31', 8);
t('有効期限の当日はまだ使える', [$r['grants'][0]['status'], B::label($r['remaining'], 8)], ['active', '21日']);

// マイナスは次の付与から差し引く（§4.3 の例）
$r = B::calculate([$g(1, '2027-01-01', 1)], [$u('2027-02-01'), $u('2027-02-02')], '2027-03-01', 8);
t('足りない分はマイナス', [B::label($r['remaining'], 8), $r['usages'][1]['shortage']], ['−1日', 16]);
$r = B::calculate([$g(1, '2027-01-01', 1), $g(2, '2027-04-01', 11)], [$u('2027-02-01'), $u('2027-02-02')], '2027-04-01', 8);
t('−1日で11日付与 → 残り10日', [B::label($r['remaining'], 8), $r['grants'][1]['debt_paid'], $r['debt']], ['10日', 16, 0]);

// 移行時の残日数（端数の時間つき）
$r = B::calculate([$g(1, '2026-04-01', 3, 'opening', 5)], [$u('2027-01-10', 'hourly', 6)], '2027-02-01', 8);
t('3日と5時間 − 6時間 ＝ 2日と7時間', B::label($r['remaining'], 8), '2日と7時間');
// 取り消した付与・0日の付与は使わない
$r = B::calculate([$g(1, '2027-01-01', 10) + ['voided_at' => '2027-01-02 10:00:00'], $g(2, '2027-01-01', 0)], [], '2027-02-01', 8);
t('取り消し・0日の付与は数えない', [$r['remaining'], $r['grants']], [0, []]);
// まだ来ていない付与
$r = B::calculate($two, [], '2027-06-01', 8);
t('付与日が先のものは future', [$r['grants'][1]['status'], B::label($r['remaining'], 8)], ['future', '10日']);
// 退職
$r = B::calculate($two, [$u('2028-02-01')], '2028-04-01', 8, '2028-03-31');
t('退職日の翌日以降は0・退職日時点の残りは残す', [$r['remaining'], B::label($r['at_retirement'], 8), $r['retired']], [0, '20日', true]);
$r = B::calculate($two, [], '2028-03-31', 8, '2028-03-31');
t('退職日の当日はまだ残っている', [B::label($r['remaining'], 8), $r['retired']], ['21日', false]);

// 表示
t('表示：半日・時間・7時間30分の人（1日8時間）', [B::label(8, 8), B::label(3 * 16 + 8, 8), B::label(2, 8), B::label(0, 8), B::label(-3, 8)], ['0.5日', '3.5日', '1時間', '0日', '−1.5時間']);
t('表示：1日7時間の人の半日', [B::label(7, 7), B::label(14 + 7, 7)], ['0.5日', '1.5日']);

// ── 年5日（09 §4.4） ──
$f5 = F::evaluate([$g(1, '2027-04-01', 10)], [$u('2027-05-01'), $u('2027-06-01', 'half'), $u('2027-07-01', 'hourly', 8)], '2028-01-10', 9);
t('5日のうち 1.5日（時間休は数えない）', [$f5['current']['required'], $f5['current']['taken'], $f5['current']['shortfall'], $f5['current']['end']], [5.0, 1.5, 3.5, '2028-03-31']);
t('9か月後（2028-01-01）を過ぎたのでお知らせ', [$f5['current']['notice_from'], $f5['current']['notice_due'], $f5['current']['overdue']], ['2028-01-01', true, false]);
$f5 = F::evaluate([$g(1, '2027-04-01', 10)], [], '2027-12-31', 9);
t('9か月前はお知らせしない', $f5['current']['notice_due'], false);
$f5 = F::evaluate([$g(1, '2027-04-01', 10)], [], '2028-04-01', 9);
t('期限を過ぎて届かなかった', [$f5['current'], $f5['periods'][0]['overdue']], [null, true]);
$f5 = F::evaluate([$g(1, '2027-04-01', 10)], array_map(fn($d) => $u($d), ['2027-05-01', '2027-05-02', '2027-05-03', '2027-05-04', '2027-05-05']), '2028-01-10', 9);
t('5日取れば満たす', [$f5['current']['met'], $f5['current']['notice_due']], [true, false]);
t('10日未満・移行時・追加付与は対象外', F::evaluate([$g(1, '2027-04-01', 7), $g(2, '2027-04-01', 12, 'opening'), $g(3, '2027-04-01', 10, 'extra')], [], '2027-05-01', 9)['periods'], []);
t('管理を始めた日より前の付与は対象外', count(F::evaluate([$g(1, '2026-04-01', 10), $g(2, '2027-04-01', 11)], [], '2027-05-01', 9, '2027-01-01')['periods']), 1);
// 期間が重なる人（09 §4.4 の例：初回 2027-01-01・2回目 2027-04-01 → 15か月）
$f5 = F::evaluate([$g(1, '2027-01-01', 10), $g(2, '2027-04-01', 11), $g(3, '2028-04-01', 12)], [], '2027-06-01', 9);
t('重なる期間はまとめる：15か月 → 6.25 → 7日（1日未満は切り上げ）', [count($f5['periods']), $f5['periods'][0]['start'], $f5['periods'][0]['end'], $f5['periods'][0]['required'], $f5['periods'][0]['merged']], [2, '2027-01-01', '2028-03-31', 7.0, true]);
t('その次の年は通常の5日', [$f5['periods'][1]['start'], $f5['periods'][1]['required'], $f5['periods'][1]['merged']], ['2028-04-01', 5.0, false]);
t('入社日ごとの付与は重ならない', count(F::evaluate([$g(1, '2027-01-01', 10), $g(2, '2028-01-01', 11)], [], '2027-06-01', 9)['periods']), 2);
t('重なりの日数（月の端数も切り上げ）', [F::required_for_merged('2027-04-02', '2029-03-31'), F::required_for_merged('2027-01-01', '2028-03-31')], [10, 7]);

// ── 時間休（09 §2.4・§4.5） ──
t('1日分の時間数（1時間未満は切り上げ）', [H::day_hours(480), H::day_hours(450), H::day_hours(361), H::day_hours(0)], [8, 8, 7, 0]);
$hg = [$g(1, '2027-04-01', 10), $g(2, '2026-04-01', 5, 'opening')];
$hu = [$u('2027-05-01', 'hourly', 30), $u('2027-03-31', 'hourly', 7), $u('2027-06-01')];
t('1年に40時間（8時間×5日）まで', H::evaluate($hg, $hu, '2027-06-10', 8), ['window_start' => '2027-04-01', 'window_end' => '2028-03-31', 'limit_hours' => 40, 'used_hours' => 30, 'remaining_hours' => 10]);
t('上限を超える申請はエラー', [H::error($hg, $hu, '2027-06-10', 10, 8), H::error($hg, $hu, '2027-06-10', 11, 8)], [null, '時間休は1年で 40時間（5日分）までです。あと 10時間 取れます。']);
t('法定の付与がまだ無ければ移行時の付与から1年', H::evaluate($hg, $hu, '2027-03-31', 8)['window_start'], '2026-04-01');
t('付与が1件も無い', H::evaluate([], [], '2027-03-31', 8)['window_start'], null);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
