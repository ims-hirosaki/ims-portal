<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/LauncherSchemeRule.php';
use IMS\Module\User\LauncherSchemeRule as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A9：許可したアプリの形式は登録できる
t('msteams:// は通す', R::is_allowed('msteams://'), true);
t('大文字でも通す', R::is_allowed('MSTeams://'), true);
t('Zoom の会議URLは通す', R::is_allowed('zoommtg://zoom.us/join?confno=123'), true);
t('前後の空白は無視', R::is_allowed('  slack://open  '), true);

// A9：危険な形式・許可していない形式は登録できない
foreach ([
    'javascript://%0aalert(1)', 'JavaScript://x', 'data://text/html,<script>', 'vbscript://x',
    'file:///etc/passwd', 'http://example.com', 'https://example.com', 'about://blank', 'ms-msdt://x',
] as $bad) {
    t("拒否：$bad", R::is_allowed($bad), false);
}
t('「://」が無い javascript: も拒否', R::is_allowed('javascript:alert(1)'), false);
t('途中に改行を挟んだ形式名も拒否', R::is_allowed("java\nscript://x"), false);
t('空白や引用符を含む値は拒否', R::is_allowed('msteams://a" onclick="x'), false);
t('100文字を超える値は拒否', R::is_allowed('msteams://' . str_repeat('a', 91)), false);
t('100文字ちょうどは通す', R::is_allowed('msteams://' . str_repeat('a', 90)), true);

// 文言
t('空のときは入力を促す', R::error(''), 'デスクトップアプリ起動URL（例：msteams://）を入力してください。');
t('許可していない形式の文言に、登録できる一覧が入る', str_contains((string) R::error('javascript://x'), 'Microsoft Teams（msteams://）'), true);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
