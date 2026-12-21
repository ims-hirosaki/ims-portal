<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['DateMath', 'LeaveUsage', 'BalanceCalculator', 'HourlyAllowanceCalculator', 'LeaveRequestCalculator'] as $c) {
    require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/' . $c . '.php';
}
use IMS\Module\PaidLeave\LeaveRequestCalculator as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$grants = [
    ['id' => 1, 'grant_type' => 'opening', 'grant_date' => '2025-04-01', 'expires_on' => '2027-03-31', 'granted_days' => '2.0', 'granted_hours' => '0', 'voided_at' => null],
    ['id' => 2, 'grant_type' => 'statutory', 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => '3.0', 'granted_hours' => '0', 'voided_at' => null],
];
$u = fn($d, $k = 'full', $h = 0) => ['date' => $d, 'kind' => $k, 'hours' => $h];
$existing = [$u('2026-05-01'), $u('2027-01-10')]; // 先の日付の決裁済みも含む
$today = '2026-12-21';

// 残り：5日 − 1日 − 先の予定1日 = 3日
$e = R::evaluate($grants, $existing, [], [$u('2027-01-20'), $u('2027-01-21')], $today, 8);
t('足りる：申請後の残り', [$e['after_label'], $e['request_label'], $e['shortage'], $e['warning'], $e['hourly_error']], ['1日', '2日', 0, null, null]);
$e = R::evaluate($grants, $existing, [$u('2027-01-15'), $u('2027-01-16', 'half')], [$u('2027-01-20'), $u('2027-01-21')], $today, 8);
// 単位は30分（1日8時間 → 1日 = 16）
t('申請中の分も引く：0.5日 足りない', [$e['after_label'], $e['shortage'], str_contains((string) $e['warning'], '0.5日 足りません')], ['−0.5日', 8, true]);
t('足りない分は今回の申請の分まで', R::evaluate($grants, array_merge($existing, [$u('2026-06-01'), $u('2026-06-02'), $u('2026-06-03'), $u('2026-06-04')]), [], [$u('2027-01-20', 'half')], $today, 8)['shortage'], 8); // もとから −1日。今回の半日だけを足りない分とする
// 期限：2027-03-31 に移行分が切れる。4月の申請は 2026 の付与（3日）からだけ
$e = R::evaluate($grants, [$u('2026-05-01'), $u('2026-05-02')], [], [$u('2027-04-10'), $u('2027-04-11'), $u('2027-04-12'), $u('2027-04-13')], $today, 8);
t('有効期限が切れた分は使えない', [$e['after_label'], $e['shortage']], ['−1日', 16]);
// 期限切れ：今日は5日あるが、4月には移行分2日が切れて3日しか無い → 申請後の残りも足りない分もそろう
$e = R::evaluate($grants, [], [], [$u('2027-04-10'), $u('2027-04-11'), $u('2027-04-12'), $u('2027-04-13')], $today, 8);
t('期限切れを見込んだ申請後の残りと足りない分', [$e['after_label'], $e['shortage'], R::overview($grants, [], [], $today, 8)['available']], ['−1日', 16, '5日']);
// 先の日の決裁済み（申請より後）も引いた残り＝申請画面の「申請できる残り − 申請」
$e = R::evaluate($grants, [$u('2027-02-01')], [$u('2027-01-10')], [$u('2027-01-20'), $u('2027-01-21')], $today, 8);
t('申請より後の予定も引く', [$e['after_label'], R::overview($grants, [$u('2027-02-01')], [$u('2027-01-10')], $today, 8)['available']], ['1日', '3日']);
t('退職日の後は0（足りないとは言わない）', R::evaluate($grants, [], [], [$u('2027-01-20')], $today, 8, '2027-01-10')['shortage'], 0);

// 時間休の上限（1日8時間 → 40時間。基準日 2026-04-01 から1年）
$hourly = array_map(fn($d) => $u($d, 'hourly', 8), ['2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01']); // 32時間
$e = R::evaluate($grants, $hourly, [], [$u('2026-12-24', 'hourly', 8)], $today, 8);
t('時間休：ちょうど40時間はよい', $e['hourly_error'], null);
$e = R::evaluate($grants, $hourly, [$u('2026-12-01', 'hourly', 2)], [$u('2026-12-24', 'hourly', 7)], $today, 8);
t('時間休：申請中も数えて超える', $e['hourly_error'], '時間休は1年で 40時間（5日分）までです。あと 6時間 取れます。');
t('時間休：次の基準日の後は数え直し', R::evaluate(array_merge($grants, [['id' => 3, 'grant_type' => 'statutory', 'grant_date' => '2027-04-01', 'expires_on' => '2029-03-31', 'granted_days' => '10.0', 'granted_hours' => '0', 'voided_at' => null]]), $hourly, [$u('2026-12-01', 'hourly', 8)], [$u('2027-04-02', 'hourly', 8)], $today, 8)['hourly_error'], null);
t('時間休：全日の申請は見ない', R::evaluate($grants, array_merge($hourly, [$u('2026-10-01', 'hourly', 8)]), [], [$u('2026-12-24')], $today, 8)['hourly_error'], null);

// 申請画面の残り
$o = R::overview($grants, $existing, [$u('2027-01-15'), $u('2027-01-16', 'hourly', 3)], $today, 8);
t('申請できる残り：4 − 先の予定1 − 申請中1日と3時間', [$o['remaining'], $o['scheduled'], $o['pending'], $o['available'], $o['available_negative']], ['4日', '1日', '1日と3時間', '1日と5時間', false]);
t('時間休の残り（申請中も引く）', [$o['hourly_remaining'], $o['hourly_limit']], [37, 40]);
$o = R::overview($grants, $existing, [$u('2027-01-15'), $u('2027-01-16'), $u('2027-01-17'), $u('2027-01-18')], $today, 8);
t('申請できる残りがマイナス', [$o['available'], $o['available_negative'], $o['scheduled'] !== null], ['−1日', true, true]);
t('予定・申請中が無ければ null', [R::overview($grants, [], [], $today, 8)['scheduled'], R::overview($grants, [], [], $today, 8)['pending']], [null, null]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
