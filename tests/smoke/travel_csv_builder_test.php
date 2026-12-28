<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 4k 交通費・車両借り上げCSVの行の組み立て（04 §4.2）
require IMS_SMOKE_ROOT . '/src/Module/Travel/ExpenseCalculator.php';
require IMS_SMOKE_ROOT . '/src/Module/Travel/TravelCsvBuilder.php';
use IMS\Module\Travel\TravelCsvBuilder as B;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$u = ['code' => 'E001', 'name' => '佐藤 一郎'];
$biz = [1 => ['code' => 'honsha', 'name' => '本社業務'], 2 => ['code' => 'hyouga', 'name' => '氷河期事業']];
$commute = ['expense_type' => 'commute', 'commute_type' => 'one_way', 'work_date' => '2026-10-02', 'distance_km' => '24.80', 'unit_price' => '27.00', 'amount' => 324, 'is_zero_suppressed' => 0, 'is_round_trip' => 0, 'business_id' => 1, 'route_from' => null, 'route_to' => null];
$veh = ['expense_type' => 'vehicle_rental', 'commute_type' => null, 'work_date' => '2026-10-03', 'distance_km' => '8.50', 'unit_price' => '21.00', 'amount' => 357, 'is_zero_suppressed' => 0, 'is_round_trip' => 1, 'business_id' => 2, 'route_from' => '自宅', 'route_to' => '有限会社安田保険_弘前'];

t('明細：通勤（片道）', B::detail_row($commute, $u, '2026-10', $biz[1], 'floor'),
  ['E001', '佐藤 一郎', '2026-10', '2026-10-02', '通勤', 'honsha', '本社業務', '', '', '片道', '12', '27.00', '324', '']);
t('明細：車両借り上げ（往復・距離は2倍して丸め）', B::detail_row($veh, $u, '2026-10', $biz[2], 'floor'),
  ['E001', '佐藤 一郎', '2026-10', '2026-10-03', '車両借り上げ', 'hyouga', '氷河期事業', '自宅', '有限会社安田保険_弘前', '往復', '17', '21.00', '357', '']);
t('明細：0円処理の備考', B::detail_row(['is_zero_suppressed' => 1, 'amount' => 0] + $commute, $u, '2026-10', $biz[1], 'floor')[13], '0円処理（有給・振替休・在宅）');
t('明細：事業未設定', B::detail_row(['business_id' => null] + $commute, $u, '2026-10', null, 'floor')[6], '（未設定）');
t('明細：削除された事業', B::detail_row(['business_id' => 99] + $commute, $u, '2026-10', null, 'floor')[6], '（削除された事業）');
t('明細：丸め設定', B::detail_row($commute, $u, '2026-10', $biz[1], 'ceil')[10], '13');

// 往路・復路に分けた通勤（4t）
t('明細：往路', B::detail_row(['commute_leg' => 'outbound'] + $commute, $u, '2026-10', $biz[1], 'floor')[9], '往路');
t('明細：復路', B::detail_row(['commute_leg' => 'inbound'] + $commute, $u, '2026-10', $biz[2], 'floor')[9], '復路');
t('明細：分けていない片道は片道のまま', B::detail_row($commute, $u, '2026-10', $biz[1], 'floor')[9], '片道');

// Excelの数式として実行させない
t('数式の無害化 =', B::text('=HYPERLINK("x")'), "'=HYPERLINK(\"x\")");
t('数式の無害化 + - @', [B::text('+1'), B::text('-1'), B::text('@a')], ["'+1", "'-1", "'@a"]);
t('通常の文字はそのまま', [B::text('自宅'), B::text(''), B::text('a=b')], ['自宅', '', 'a=b']);
t('明細：出発地の数式も無害化', B::detail_row(['route_from' => '=1+1'] + $veh, $u, '2026-10', $biz[2], 'floor')[7], "'=1+1");
t('明細：氏名の数式も無害化', B::detail_row($veh, ['code' => 'E001', 'name' => '@x'], '2026-10', $biz[2], 'floor')[1], "'@x");

// 事業別の集計
$recs = [$commute, ['business_id' => 2, 'amount' => 648] + $commute, ['business_id' => 1, 'amount' => 648] + $commute, ['business_id' => null, 'amount' => 100] + $commute, $veh, ['business_id' => 99, 'amount' => 10] + $veh];
$rows = B::summary_rows($recs, $u, '2026-10', $biz);
t('集計：通勤→車両借り上げ、事業マスタ順、削除済み、未設定は最後', array_map(fn($r) => $r[3] . ':' . $r[5], $rows),
  ['通勤:本社業務', '通勤:氷河期事業', '通勤:（未設定）', '車両借り上げ:氷河期事業', '車両借り上げ:（削除された事業）']);
t('集計：件数と金額', [$rows[0][6], $rows[0][7], $rows[1][6], $rows[1][7]], ['2', '972', '1', '648']);
t('集計：事業コード', $rows[0][4], 'honsha');
t('集計：空', B::summary_rows([], $u, '2026-10', $biz), []);

// CSV本体
$csv = B::to_csv(['a', 'b'], [['x,y', 'He said "hi"'], ["l1\nl2", '']]);
t('BOM付きUTF-8', substr($csv, 0, 3), "\xEF\xBB\xBF");
t('改行はCR+LF・引用符', substr($csv, 3), "a,b\r\n\"x,y\",\"He said \"\"hi\"\"\"\r\n\"l1\nl2\",\r\n");
t('見出しの列数が行と一致', [count(B::DETAIL_HEADERS), count(B::detail_row($commute, $u, '2026-10', $biz[1], 'floor')), count(B::SUMMARY_HEADERS), count($rows[0])], [14, 14, 8, 8]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
