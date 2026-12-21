<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/RetireGuard.php';
use IMS\Module\User\RetireGuard as G;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A8：自分自身と最後のシステム管理者は退職にしない
t('ほかの一般社員は退職にできる', G::error(false, false, 0), null);
t('自分自身は退職にできない（一般の人事担当）', G::error(true, false, 0), G::SELF_MESSAGE);
t('自分自身は退職にできない（管理者が複数いても）', G::error(true, true, 3), G::SELF_MESSAGE);
t('最後の1人の管理者は退職にできない', G::error(false, true, 1), G::LAST_ADMIN_MESSAGE);
t('管理者が2人以上いれば、ほかの管理者は退職にできる', G::error(false, true, 2), null);
t('数え間違いで0人でも止める', G::error(false, true, 0), G::LAST_ADMIN_MESSAGE);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
