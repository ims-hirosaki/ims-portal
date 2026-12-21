<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['DateMath', 'LeaveUsage', 'BalanceCalculator', 'FiveDayObligationCalculator', 'HourlyAllowanceCalculator', 'EmployeeLeaveStatus', 'LeaveNoticeCalculator'] as $c) {
    require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/' . $c . '.php';
}
use IMS\Module\PaidLeave\LeaveNoticeCalculator as N;
use IMS\Module\PaidLeave\FiveDayObligationCalculator as F;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$g = fn($id, $date, $exp, $days, $type = 'statutory', $void = null) => ['id' => $id, 'grant_type' => $type, 'grant_date' => $date, 'expires_on' => $exp, 'granted_days' => (string) $days, 'granted_hours' => 0, 'voided_at' => $void];
$u = fn($d, $k = 'full', $h = 0) => ['date' => $d, 'kind' => $k, 'hours' => $h];
$grants = [$g(1, '2025-04-01', '2027-03-31', 3, 'opening'), $g(2, '2026-04-01', '2028-03-31', 10)];

// 有効期限：期限の1か月前から
t('期限の1か月より前は出さない', N::expiring($grants, [], '2027-02-27', 8), []);
t('期限の1か月前から出す', N::expiring($grants, [], '2027-02-28', 8), [['date' => '2027-03-31', 'units' => 48, 'grant_id' => 1]]);
t('期限の当日まで出す・翌日は出さない', [count(N::expiring($grants, [], '2027-03-31', 8)), N::expiring($grants, [], '2027-04-01', 8)], [1, []]);
t('先の予定も古い付与から使ったとして数える', N::expiring($grants, [$u('2026-05-01'), $u('2027-03-10'), $u('2027-03-11', 'half')], '2027-03-01', 8)[0]['units'], 8);
t('使い切る予定なら出さない', N::expiring($grants, [$u('2027-03-10'), $u('2027-03-11'), $u('2027-03-12')], '2027-03-01', 8), []);
t('取り消した付与・退職日より後に切れる付与は出さない', [N::expiring([$g(1, '2025-04-01', '2027-03-31', 3, 'opening', '2026-01-01 00:00:00')], [], '2027-03-01', 8), N::expiring($grants, [], '2027-03-01', 8, '2027-03-20')], [[], []]);

// 本人向け（年5日＋期限）
$five = F::evaluate($grants, [$u('2026-05-01')], '2027-01-05', 9, '2026-04-01'); // 2026-04-01〜2027-03-31・お知らせは 2027-01-01 から
$n = N::staff($grants, [$u('2026-05-01')], $five, '2027-01-05', 8);
t('年5日：お知らせ（金）', [count($n), $n[0]['kind'], $n[0]['tone'], $n[0]['text']], [1, 'five', 'warning', '年5日の有給：3月31日までに、あと 4日 取る必要があります（法律で決まっています）。早めに申請してください。']);
$us = [$u('2026-05-01'), $u('2027-02-01'), $u('2027-02-02')];
$n = N::staff($grants, $us, F::evaluate($grants, $us, '2027-01-05', 9, '2026-04-01'), '2027-01-05', 8);
t('年5日：予定が足りないときは予定に触れる', str_contains($n[0]['text'], '決裁済みの予定（2日）のほかにも、'), true);
$us = array_merge($us, [$u('2027-02-03'), $u('2027-02-04', 'half'), $u('2027-02-05', 'half')]);
$n = N::staff($grants, $us, F::evaluate($grants, $us, '2027-01-05', 9, '2026-04-01'), '2027-01-05', 8);
t('年5日：予定で届くなら青で「取れば届きます」', [$n[0]['tone'], $n[0]['text']], ['info', '年5日の有給：3月31日までに、あと 4日 取る必要があります。決裁済みの予定（4日）を取れば届きます。']);
$n = N::staff($grants, [$u('2026-05-01')], F::evaluate($grants, [$u('2026-05-01')], '2027-03-05', 9, '2026-04-01'), '2027-03-05', 8);
t('年5日と期限を両方', [array_column($n, 'kind'), $n[1]['text']], [['five', 'expiry'], '3月31日を過ぎると、2日 の有給が消えます（付与日から2年の有効期限）。']);
t('お知らせ前（9か月前）は年5日を出さない', N::staff($grants, [], F::evaluate($grants, [], '2026-12-31', 9, '2026-04-01'), '2026-12-31', 8), []);
t('退職日を過ぎたら何も出さない', N::staff($grants, [], F::evaluate($grants, [], '2027-03-05', 9, '2026-04-01'), '2027-03-05', 8, '2027-03-01'), []);
t('年をまたぐ日付は年から', N::date_label('2027-03-31', '2026-12-22'), '2027年3月31日');

// 人事向け
$user = fn($id) => (object) ['ID' => $id];
t('付与待ちの人数（今日までの人だけ・同じ人は1人）', N::waiting_count([
    ['user' => $user(2), 'entry' => ['ready' => true]], ['user' => $user(2), 'entry' => ['ready' => true]],
    ['user' => $user(3), 'entry' => ['ready' => false]], ['user' => $user(4), 'entry' => ['ready' => true]],
]), 2);
t('付与待ちなし', N::waiting_count([]), 0);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
