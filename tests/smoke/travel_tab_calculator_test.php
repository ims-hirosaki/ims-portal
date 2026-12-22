<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 4e 交通費タブの表示データ（04 §4.1）
require IMS_SMOKE_ROOT . '/src/Module/Travel/ExpenseCalculator.php';
require IMS_SMOKE_ROOT . '/src/Module/Travel/TravelTabCalculator.php';
use IMS\Module\Travel\TravelTabCalculator as T;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$biz = [1 => ['id' => 1, 'name' => '本社業務', 'color' => '#1E3A5F'], 2 => ['id' => 2, 'name' => '氷河期事業', 'color' => '#2E7D32']];
$rec = fn($date, $ct, $km, $amt, $bid, $z = 0, $leg = null) => ['work_date' => $date, 'commute_type' => $ct, 'commute_leg' => $leg, 'distance_km' => $km, 'amount' => $amt, 'business_id' => $bid, 'is_zero_suppressed' => $z];
$commutes = [
  $rec('2026-10-01', 'round_trip', '24.80', 648, 1),
  $rec('2026-10-02', 'one_way', '24.80', 324, 2),
  $rec('2026-10-05', 'round_trip', '24.80', 0, null, 1),   // 有給
  $rec('2026-10-06', 'round_trip', '24.80', 648, null),    // 事業未設定
  $rec('2026-10-07', 'round_trip', '24.80', 0, 1, 1),      // 理由不明の0円
  $rec('2026-10-08', 'round_trip', '24.80', 648, 99),      // マスタに無い事業
];
$flags = ['2026-10-05' => 'paid_leave'];
$rows = T::rows('2026-10-01', '2026-10-09', $commutes, $biz, $flags, 'floor');
t('期間の日数ぶん行がある', count($rows), 9);
t('土日の判定（10/3 土・10/4 日）', [$rows[2]['is_weekend'], $rows[3]['is_weekend'], $rows[0]['is_weekend']], [true, true, false]);
t('曜日', [$rows[0]['weekday'], $rows[2]['weekday']], [4, 6]);
t('レコードのない日', [$rows[2]['record'], $rows[2]['business_unset']], [null, false]);
t('往復の内容と距離', [$rows[0]['content'], $rows[0]['distance'], $rows[0]['amount']], ['通勤（往復）', 24, 648]);
t('片道の内容と距離（往復距離の半分）', [$rows[1]['content'], $rows[1]['distance']], ['通勤（片道）', 12]);
t('事業のひも付け', $rows[1]['business']['name'], '氷河期事業');
t('有給の0円処理ラベル', [$rows[4]['is_zero'], $rows[4]['zero_label']], [true, '※有給（0円処理）']);
t('事業未設定', [$rows[5]['business'], $rows[5]['business_unset']], [null, true]);
t('理由不明の0円', $rows[6]['zero_label'], '※0円処理');
t('マスタに無い事業', $rows[7]['business']['name'], '（削除された事業）');
t('丸め設定が距離に効く（切り上げ）', T::rows('2026-10-01', '2026-10-01', $commutes, $biz, [], 'ceil')[0]['distance'], 25);

$s = T::summary($rows, $biz);
t('月合計', $s['total_amount'], 648 + 324 + 0 + 648 + 0 + 648);
t('件数', $s['total_days'], 6);
t('未設定の日数は 10/6 だけ（10/5 は0円の有給なので数えない。提出チェックと同じ。A45）', $s['unset_days'], 1);
t('事業別の並び（マスタ順→削除済み→未設定）', array_keys($s['by_business']), [1, 2, 99, 0]);
t('本社業務：10/1 と 10/7 の2日・648円', [$s['by_business'][1]['days'], $s['by_business'][1]['amount']], [2, 648]);
t('氷河期：1日・324円', [$s['by_business'][2]['days'], $s['by_business'][2]['amount']], [1, 324]);
t('未設定：2日・648円・色なし', [$s['by_business'][0]['days'], $s['by_business'][0]['amount'], $s['by_business'][0]['color']], [2, 648, null]);
t('空の月', T::summary(T::rows('2026-10-01', '2026-10-03', [], $biz, [], 'floor'), $biz), ['by_business' => [], 'total_amount' => 0, 'total_days' => 0, 'unset_days' => 0, 'no_price_days' => 0]);
$np = fn(string $price, int $zero, string $km = '24.80') => T::summary(T::rows('2026-10-01', '2026-10-01', [['id' => 1, 'work_date' => '2026-10-01', 'commute_type' => 'round_trip', 'commute_leg' => null, 'distance_km' => $km, 'unit_price' => $price, 'amount' => 0, 'business_id' => null, 'is_zero_suppressed' => $zero]], $biz, [], 'floor'), $biz)['no_price_days'];
t('A12：単価が無くて0円の日を数える（有給の0円・単価ありは数えない）', [$np('0.00', 0), $np('0.00', 1), $np('27.00', 0)], [1, 0, 0]);
// 往路・復路に分けた日（4t）
$split = [$rec('2026-10-01', 'one_way', '24.80', 324, 1, 0, 'outbound'), $rec('2026-10-01', 'one_way', '24.80', 324, 2, 0, 'inbound'), $rec('2026-10-02', 'round_trip', '24.80', 648, 1)];
$sr = T::rows('2026-10-01', '2026-10-03', $split, $biz, [], 'floor');
t('分けた日は2行（往路→復路）、他の日と合わせて4行', [count($sr), $sr[0]['leg'], $sr[1]['leg'], $sr[0]['date'], $sr[1]['date']], [4, 'outbound', 'inbound', '2026-10-01', '2026-10-01']);
t('内容ラベル', [$sr[0]['content'], $sr[1]['content'], $sr[2]['content']], ['通勤（往路）', '通勤（復路）', '通勤（往復）']);
t('分けた各件の距離（往復距離の半分を丸め）', [$sr[0]['distance'], $sr[1]['distance']], [12, 12]);
t('分けられるのは通常の往復だけ', [$sr[0]['can_split'], $sr[1]['can_split'], $sr[2]['can_split']], [false, false, true]);
t('0円処理・片道は分けられない', [T::rows('2026-10-05', '2026-10-05', [$rec('2026-10-05', 'round_trip', '24.80', 0, 1, 1)], $biz, [], 'floor')[0]['can_split'], T::rows('2026-10-02', '2026-10-02', [$rec('2026-10-02', 'one_way', '24.80', 324, 1)], $biz, [], 'floor')[0]['can_split']], [false, false]);
t('レコードのない日は1行・分割不可', [$sr[3]['record'], $sr[3]['can_split']], [null, false]);
$ss = T::summary($sr, $biz);
t('分けた日の事業別集計（本社 324+648・氷河期 324）', [$ss['by_business'][1]['amount'], $ss['by_business'][2]['amount'], $ss['total_amount']], [972, 324, 1296]);
t('日数は重複しない日で数える（本社は10/1と10/2の2日、氷河期は10/1の1日、合計2日）', [$ss['by_business'][1]['days'], $ss['by_business'][2]['days'], $ss['total_days']], [2, 1, 2]);
$both = T::summary(T::rows('2026-10-01', '2026-10-01', [$rec('2026-10-01', 'one_way', '24.80', 324, 1, 0, 'outbound'), $rec('2026-10-01', 'one_way', '24.80', 324, 1, 0, 'inbound')], $biz, [], 'floor'), $biz);
t('往路・復路が同じ事業なら、その事業の日数は1日', [$both['by_business'][1]['days'], $both['by_business'][1]['amount']], [1, 648]);
$un = T::summary(T::rows('2026-10-01', '2026-10-01', [$rec('2026-10-01', 'one_way', '24.80', 324, null, 0, 'outbound'), $rec('2026-10-01', 'one_way', '24.80', 324, null, 0, 'inbound')], $biz, [], 'floor'), $biz);
t('往路・復路とも未設定でも、未設定の日数は1日', $un['unset_days'], 1);
t('曜日ラベル', [T::weekday_label(0), T::weekday_label(6)], ['日', '土']);
// 4ac 複数事業の日の最多の事業：設定済みでその事業なら business_is_top、未設定なら候補
$top = T::rows('2026-10-01', '2026-10-06', $commutes, $biz, $flags, 'floor', ['2026-10-01' => 1, '2026-10-02' => 1, '2026-10-06' => 2]);
t('最多の事業が入っている日は business_is_top', $top[0]['business_is_top'], true);
t('別の事業が入っている日は business_is_top にしない', $top[1]['business_is_top'], false);
t('未設定の日は候補（business_is_top ではない）', [$top[5]['suggested_business_id'], $top[5]['business_is_top']], [2, false]);
t('複数事業でない日は false', $top[4]['business_is_top'], false);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
