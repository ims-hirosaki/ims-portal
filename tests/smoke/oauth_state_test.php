<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/Auth/OAuthState.php';
use IMS\Module\User\Auth\OAuthState as S;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$mine = str_repeat('a', 32); $other = str_repeat('b', 32);
$p = S::payload('https://example.com/portal/approval/', $mine);
t('戻り先を控える', $p['return_url'], 'https://example.com/portal/approval/');
t('合言葉そのものは控えない', str_contains(json_encode($p), $mine), false);
t('始めたブラウザ → 通す', S::matches($p, $mine), true);
t('別のブラウザ → 通さない', S::matches($p, $other), false);
t('Cookie が無い・壊れている → 通さない', [S::matches($p, ''), S::matches($p, $mine . "\n")], [false, false]);
t('控えが無い・古い形 → 通さない', [S::matches(false, $mine), S::matches(1, $mine), S::matches(['return_url' => ''], $mine)], [false, false, false]);
t('空の合言葉で控えても通らない', S::matches(S::payload('', ''), ''), false);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
