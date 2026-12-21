<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/Csv/CsvAccountGuard.php';
use IMS\Module\User\Csv\CsvAccountGuard as G;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A1：管理者アカウントは、管理者以外の取り込みでは変更しない
t('人事担当が管理者の行を取り込む → エラー', G::protected_account_error(true, false), G::ADMIN_PROTECTED_MESSAGE);
t('管理者が管理者の行を取り込む → 通す', G::protected_account_error(true, true), null);
t('人事担当が一般社員の行を取り込む → 通す', G::protected_account_error(false, false), null);
t('管理者が一般社員の行を取り込む → 通す', G::protected_account_error(false, true), null);
t('文言は平易な日本語で理由が分かる', str_contains(G::ADMIN_PROTECTED_MESSAGE, 'システム管理者以外はCSVで変更できない'), true);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
