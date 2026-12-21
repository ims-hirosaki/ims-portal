<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/RetirementGuard.php';
use IMS\Module\User\RetirementGuard as G;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A8：自分自身は退職にできない（管理者でも人事担当でも）
t('管理者が自分を退職 → 止める', G::block_reason(true, true, 3), G::SELF_MESSAGE);
t('人事担当が自分を退職 → 止める', G::block_reason(true, false, 0), G::SELF_MESSAGE);

// A8：在籍中の最後のシステム管理者は退職にできない
t('ほかに在籍中の管理者がいない管理者 → 止める', G::block_reason(false, true, 0), G::LAST_ADMIN_MESSAGE);
t('ほかに在籍中の管理者が1人いる管理者 → 通す', G::block_reason(false, true, 1), null);
t('一般社員は、管理者の人数に関係なく通す', G::block_reason(false, false, 0), null);

// 本人かつ最後の管理者なら、本人の理由を優先して出す
t('本人かつ最後の管理者 → 本人の文言', G::block_reason(true, true, 0), G::SELF_MESSAGE);

// 文言は平易な日本語で、どうすればよいかが分かる
t('本人の文言に代わりの手順がある', str_contains(G::SELF_MESSAGE, 'ほかのシステム管理者か人事管理担当者に操作してもらって'), true);
t('最後の管理者の文言に代わりの手順がある', str_contains(G::LAST_ADMIN_MESSAGE, '先にほかのシステム管理者を用意して'), true);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
