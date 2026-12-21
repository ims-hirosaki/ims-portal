<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['DateMath', 'PaidLeaveSettings', 'GrantScheduleCalculator', 'GrantDaysCalculator', 'OpeningImportCalculator', 'GrantEditRule', 'GrantRepository', 'DueGrantCalculator', 'LeaveUsage', 'BalanceCalculator', 'FiveDayObligationCalculator', 'HourlyAllowanceCalculator', 'EmployeeLeaveStatus'] as $c) {
    require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/' . $c . '.php';
}
use IMS\Module\PaidLeave\DueGrantCalculator as D;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$set   = ['grant_mode' => 'uniform', 'uniform_month' => 4, 'uniform_day' => 1, 'notice_after_months' => 9, 'start_date' => '2026-04-01'];
$terms = ['hire_date' => '2026-07-01', 'weekly_work_days' => '5', 'annual_work_days' => '', 'end_date' => ''];
$pick  = fn(array $list) => array_map(fn($e) => [$e['date'], $e['stage'], $e['calculated_days'], $e['ready']], $list);

// 全員そろえる：7月1日入社 → 初回 2027-01-01（10日）→ 2回目 2027-04-01（11日）
t('付与日の30日前から出る', $pick(D::due($terms, 8, $set, [], '2026-12-02')), [['2027-01-01', 0, 10, false]]);
t('31日前は出ない', D::due($terms, 8, $set, [], '2026-12-01'), []);
$e = D::due($terms, 8, $set, [], '2027-03-05');
t('付与日が来た・次の分も30日前から', $pick($e), [['2027-01-01', 0, 10, true], ['2027-04-01', 1, 11, false]]);
t('根拠：勤続・期限・確かめる期間・過ぎた日数', [$e[0]['service_months'], $e[0]['expires_on'], $e[0]['check_from'], $e[0]['check_to'], $e[0]['overdue_days'], $e[0]['problem']], [6, '2028-12-31', '2026-07-01', '2026-12-31', 63, null]);
t('2回目の確かめる期間は前回の付与日から（前倒しの期間）', [$e[1]['check_from'], $e[1]['check_to'], $e[1]['service_months']], ['2027-01-01', '2027-03-31', 9]);

// 済んだもの
$g = fn($date, $type = 'statutory', $voided = null, $days = '10.0') => ['grant_date' => $date, 'grant_type' => $type, 'voided_at' => $voided, 'granted_days' => $days];
t('付与済みは出ない', $pick(D::due($terms, 8, $set, [$g('2027-01-01')], '2027-03-05')), [['2027-04-01', 1, 11, false]]);
t('付与しなかった記録（0日）も済み', count(D::due($terms, 8, $set, [$g('2027-01-01', 'statutory', null, '0.0')], '2027-03-05')), 1);
t('取り消したらまた出る', count(D::due($terms, 8, $set, [$g('2027-01-01', 'statutory', '2027-01-05 00:00:00')], '2027-03-05')), 2);
t('同じ日の移行時の残日数も済み', count(D::due($terms, 8, $set, [$g('2027-01-01', 'opening')], '2027-03-05')), 1);
t('追加付与は関係ない', count(D::due($terms, 8, $set, [$g('2027-01-01', 'extra')], '2027-03-05')), 2);

// 管理を始めた日・退職・未登録
$old = ['hire_date' => '2020-04-01'] + $terms;
t('管理を始めた日より前の付与日は出ない', $pick(D::due($old, 8, $set, [], '2026-12-21')), [['2026-04-01', 6, 20, true]]);
t('管理を始めた日が無ければ何も出さない', D::due($old, 8, ['start_date' => ''] + $set, [], '2026-12-21'), []);
t('入社日が無ければ何も出さない', D::due(['hire_date' => ''] + $terms, 8, $set, [], '2026-12-21'), []);
t('退職日より後は出ない・退職日の当日は出る', [count(D::due(['end_date' => '2026-12-31'] + $terms, 8, $set, [], '2027-03-05')), count(D::due(['end_date' => '2027-01-01'] + $terms, 8, $set, [], '2027-03-05'))], [0, 1]);
$nodays = D::due(['weekly_work_days' => ''] + $terms, 8, $set, [], '2027-01-05');
t('週の日数が未登録', [$nodays[0]['calculated_days'], str_contains((string) $nodays[0]['problem'], '未登録')], [null, true]);
$part = D::due(['weekly_work_days' => '3'] + $terms, 6, $set, [], '2027-01-05');
t('比例付与（週3日・1日6時間）', [$part[0]['calculated_days'], $part[0]['proportional'], $part[0]['weekly_days_row'], $part[0]['weekly_hours']], [5, true, 3, 18.0]);
$tiny = D::due(['annual_work_days' => '40'] + $terms, 8, $set, [], '2027-01-05');
t('年間48日未満は付与なし', [$tiny[0]['calculated_days'], str_contains((string) $tiny[0]['problem'], '48日未満')], [0, true]);
t('入社日ごと', $pick(D::due(['hire_date' => '2025-10-15'] + $terms, 8, ['grant_mode' => 'hire_date'] + $set, [], '2026-12-21')), [['2026-04-15', 0, 10, true]]);

// 付与する・しない
$ready = $e[0]; $later = $e[1];
t('計算どおり（理由なし）', D::check_grant($ready, '10', ''), ['days' => 10.0, 'errors' => []]);
t('付与日前は付与できない', D::check_grant($later, '11', '')['errors'], ['付与日がまだ来ていません。付与日より前には付与できません。']);
t('日数を変えたら理由が要る', [str_contains(D::check_grant($ready, '9.5', '')['errors'][0] ?? '', '理由'), D::check_grant($ready, '9.5', '前の会社の勤続を通算')['days']], [true, 9.5]);
t('日数は0.5刻み・0は不可', [D::check_grant($ready, '0', 'x')['days'], D::check_grant($ready, '1.2', 'x')['days'], D::check_grant($ready, '41', 'x')['days'], D::check_grant($ready, 'abc', 'x')['days']], [null, null, null, null]);
t('付与できない理由がある行', D::check_grant($nodays[0], '10', '')['errors'] !== [], true);
t('しない：理由は必須', [D::check_skip($ready, ''), D::check_skip($ready, '出勤率が8割未満'), D::check_skip($later, 'x') !== []], [['付与しない理由を入れてください（例：出勤率が8割に届かなかった）。'], [], true]);
t('しない：理由は100文字まで', D::check_skip($ready, str_repeat('a', 101)) !== [], true);

$r = D::record(5, $ready, 10.0, '');
t('保存する行', [$r['user_id'], $r['grant_date'], $r['expires_on'], $r['granted_days'], $r['calculated_days'], $r['service_months'], $r['weekly_work_days'], $r['annual_work_days'], $r['weekly_work_hours'], $r['is_proportional'], $r['note']], [5, '2027-01-01', '2028-12-31', 10.0, 10, 6, 5, null, 40.0, 0, null]);
t('日数を変えた行の備考', D::record(5, $ready, 9.5, '前の会社の勤続を通算')['note'], '計算は10日。前の会社の勤続を通算');
t('付与しない行', [D::record(5, $ready, 0.0, '出勤率が8割未満')['granted_days'], D::record(5, $ready, 0.0, '出勤率が8割未満')['note']], [0.0, '付与なし：出勤率が8割未満']);

t('勤続の月数（月末）', [D::service_months('2025-08-31', '2026-02-28'), D::service_months('2025-07-01', '2026-01-01'), D::service_months('2025-07-15', '2026-01-14'), D::service_months('2020-04-01', '2026-04-01')], [6, 6, 5, 72]);
t('勤続の表示', [D::service_label(6), D::service_label(18), D::service_label(72), D::service_label(0)], ['6か月', '1年6か月', '6年', '0か月']);
t('0日の付与は「付与なし」と出す', \IMS\Module\PaidLeave\EmployeeLeaveStatus::amount_label(0.0, 0), '付与なし');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
