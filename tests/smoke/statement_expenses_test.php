<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 4i 集計表タブ用の事業別内訳（04 §3.4）
require IMS_SMOKE_ROOT . '/src/Module/Travel/StatementExpensesCalculator.php';
use IMS\Module\Travel\StatementExpensesCalculator as S;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$biz = [1 => ['id' => 1, 'name' => '本社業務', 'color' => '#1E3A5F'], 2 => ['id' => 2, 'name' => '氷河期事業', 'color' => '#2E7D32']];
$r = fn($bid, $amt) => ['business_id' => $bid, 'amount' => $amt];
$x = S::by_business([$r(2, 324), $r(1, 648), $r(null, 648), $r(1, 648), $r(99, 100), $r(1, 0)], $biz);
t('並び：マスタ順 → マスタに無い事業 → 未設定', array_column($x['rows'], 'name'), ['本社業務', '氷河期事業', '（削除された事業）', '事業未設定']);
t('事業別の金額と件数', [$x['rows'][0]['amount'], $x['rows'][0]['count'], $x['rows'][1]['amount']], [1296, 3, 324]);
t('合計（未設定も含める）', $x['total'], 1296 + 324 + 100 + 648);
t('未設定の件数', $x['unset_count'], 1);
t('色', [$x['rows'][0]['color'], $x['rows'][3]['color']], ['#1E3A5F', null]);
t('空', S::by_business([], $biz), ['rows' => [], 'total' => 0, 'unset_count' => 0]);
t('文字列の business_id・amount（DBの値）', S::by_business([['business_id' => '2', 'amount' => '324']], $biz)['rows'][0]['amount'], 324);
// スナップショットの保存形式（4s）
$ex = ['commute' => S::by_business([$r(1, 648), $r(null, 100)], $biz), 'vehicle' => S::by_business([$r(2, 357)], $biz)];
$json = S::encode_snapshot($ex);
t('保存形式：版・日本語がそのまま', [str_contains($json, '"version":1'), str_contains($json, '本社業務')], [true, true]);
$back = S::decode_snapshot($json);
t('往復で同じ集計に戻る', $back, $ex);
t('壊れたJSON・空は null', [S::decode_snapshot('{壊れた'), S::decode_snapshot(''), S::decode_snapshot(null)], [null, null, null]);
t('知らない版は null', S::decode_snapshot('{"version":2,"commute":{"rows":[],"total":0},"vehicle":{"rows":[],"total":0}}'), null);
t('通勤・借り上げの片方が無いと null', S::decode_snapshot('{"version":1,"commute":{"rows":[],"total":0}}'), null);
t('合計が整数でないと null', S::decode_snapshot('{"version":1,"commute":{"rows":[],"total":"x"},"vehicle":{"rows":[],"total":0}}'), null);
t('行に必要な項目が無いと null', S::decode_snapshot('{"version":1,"commute":{"rows":[{"name":"a"}],"total":0},"vehicle":{"rows":[],"total":0}}'), null);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
