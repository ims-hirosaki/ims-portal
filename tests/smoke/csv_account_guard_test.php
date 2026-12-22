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
// A28：ほかの人が使っているメールアドレスの行は取り込まない
t('メール：だれも使っていない', [G::email_conflict_error('a@example.com', null, 5), G::email_conflict_error('a@example.com', null, null)], [null, null]);
t('メール：本人のメールのまま', G::email_conflict_error('a@example.com', 5, 5), null);
t('メール：更新で、ほかの人のメール → エラー', G::email_conflict_error('a@example.com', 6, 5), 'メールアドレス「a@example.com」は既に別ユーザーで使用されているため、この行は取り込みませんでした。');
t('メール：新規で、ほかの人のメール → エラー', G::email_conflict_error('a@example.com', 6, null) !== null, true);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
