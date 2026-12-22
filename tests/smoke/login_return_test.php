<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Core/LoginReturn.php';
use IMS\Core\LoginReturn as L;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$p = 'https://portal.example.com/portal/';

foreach ([$p, $p . 'approval/?view=review&id=12', $p . 'attendance/?ym=2026-12&q=%E5%BC%98', $p . 'approval/?note=a..b'] as $u) {
    t("使える：$u", L::sanitize($u, $p), $u);
}
$ng = [
    '空' => '', '別のサイト' => 'https://evil.example/portal/', '別のサイト（//）' => '//evil.example/portal/',
    '似たドメイン' => 'https://portal.example.com.evil.example/portal/', '@ を使う' => 'https://portal.example.com@evil.example/portal/',
    'javascript' => 'javascript:alert(1)', 'http（別の方式）' => 'http://portal.example.com/portal/', '管理画面' => 'https://portal.example.com/wp-admin/',
    'portal で始まる別の場所' => 'https://portal.example.com/portal-x/', '外へ出る ..' => $p . '../wp-login.php?action=logout',
    '外へ出る %2e%2e' => $p . '%2e%2E/wp-login.php', 'ログイン画面' => $p . 'login/?redirect_to=x', 'ログイン画面（/ なし）' => $p . 'login', 'ログイン画面（大文字）' => $p . 'Login/',
    '改行' => $p . "x\r\nLocation: https://evil.example/", '末尾の改行' => $p . "\n", '逆スラッシュ' => $p . '\\evil', '引用符' => $p . '"onclick=', '長すぎる' => $p . str_repeat('a', 2000),
];
foreach ($ng as $label => $u) { t("使えない：$label", L::sanitize($u, $p), ''); }
t('login で始まる別の画面は使える', L::sanitize($p . 'login-help/', $p), $p . 'login-help/');
t('理由：退職', L::reason_message('retired'), 'このアカウントは無効化されています。');
t('理由：時間切れ', L::reason_message('timeout'), 'ログインの有効期限が切れました。もう一度ログインしてください。');
t('理由：知らない値・なし', [L::reason_message('x'), L::reason_message('')], ['', '']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
