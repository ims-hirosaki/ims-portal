<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5p ヘッダーの🔔（SummaryAggregator::badge_response）：件数は合計・開く画面は件数のあるキーのうち order の小さいもの
define('ABSPATH', '/');
require dirname(__DIR__, 2) . '/src/Core/SummaryAggregator.php';
use IMS\Core\SummaryAggregator as A;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$links = ['approval' => ['url' => '/portal/approval/?tab=history', 'order' => 10], 'timecard' => ['url' => '/portal/timecard/', 'order' => 30]];
t('両方あれば稟議を先に開く', A::badge_response(['badge_count' => ['timecard' => 1, 'approval' => 2], 'badge_links' => $links]), ['count' => 3, 'target' => '/portal/approval/?tab=history']);
t('打刻漏れだけなら打刻', A::badge_response(['badge_count' => ['timecard' => 1, 'approval' => 0], 'badge_links' => $links]), ['count' => 1, 'target' => '/portal/timecard/']);
t('0件なら開く画面なし', A::badge_response(['badge_count' => ['timecard' => 0, 'approval' => 0], 'badge_links' => $links]), ['count' => 0, 'target' => null]);
t('リンクを出さないモジュールは件数だけ', A::badge_response(['badge_count' => ['other' => 2]]), ['count' => 2, 'target' => null]);
t('寄与が無い', A::badge_response([]), ['count' => 0, 'target' => null]);
t('従来の数値の形も読む', A::badge_response(['badge_count' => 4]), ['count' => 4, 'target' => null]);
t('マイナスや壊れたリンクは無視', A::badge_response(['badge_count' => ['a' => -3, 'b' => 1], 'badge_links' => ['b' => ['url' => '']]]), ['count' => 1, 'target' => null]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
