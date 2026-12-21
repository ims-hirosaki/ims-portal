<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/DeferredProfileSave.php';
use IMS\Module\User\DeferredProfileSave as G;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A7：社員編集画面の保存は「印 → （エラーが無ければ）profile_update で保存」
t('印が無い社員は保存しない（CSV 取り込みなど別経路の更新）', G::take(5), false);
G::mark(5);
t('印を付けた社員は保存する', G::take(5), true);
t('同じリクエストで二度目は保存しない（退職処理などで更新が重なっても）', G::take(5), false);
G::mark(7);
t('別の社員の印では保存しない', G::take(8), false);
t('印を付けた社員だけ保存する', G::take(7), true);
G::mark(0);
t('0 は印にならない', G::take(0), false);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
