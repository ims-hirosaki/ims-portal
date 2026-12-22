<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/Auth/GoogleDomain.php';
use IMS\Module\User\Auth\GoogleDomain as G;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A49：許可ドメインは認証設定の値1か所
t('先頭の @ を外し小文字にそろえる', G::normalize(' @Example.CO.JP '), 'example.co.jp');
t('空なら既定のドメイン', G::normalize(''), 'ims-hirosaki.com');
t('画面に出す形', G::label('example.co.jp'), '@example.co.jp');
t('許可ドメインのメールは通す', G::matches('Taro@Example.co.jp', 'example.co.jp'), true);
t('設定を変えたら古いドメインは通さない', G::matches('taro@ims-hirosaki.com', 'example.co.jp'), false);
t('サブドメインは別扱い', G::matches('taro@sub.example.co.jp', 'example.co.jp'), false);
t('末尾が似ているだけの別ドメインは通さない', G::matches('taro@badexample.co.jp', 'example.co.jp'), false);
// A30：会社の Google Workspace のアカウントか
t('会社のアカウント（大文字小文字は区別しない）', G::is_hosted_by('Example.co.jp', 'example.co.jp'), true);
t('個人のアカウント（hd なし）は通さない', G::is_hosted_by('', 'example.co.jp'), false);
t('hd なしは、設定が空でも通さない', G::is_hosted_by('', ''), false);
t('別の会社・サブドメインは通さない', [G::is_hosted_by('other.example', 'example.co.jp'), G::is_hosted_by('sub.example.co.jp', 'example.co.jp')], [false, false]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
