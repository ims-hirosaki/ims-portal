<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/LauncherSchemeRule.php';
use IMS\Module\User\LauncherSchemeRule as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A9：起動URLに保存・表示してよい値
foreach (['msteams://', 'zoommtg://zoom.us/join?confno=123', 'slack://open', 'ms-word:ofe|u|https://example.com/a.docx', 'webex://', 'mailto:soumu@example.com', 'myapp-custom+v2://x'] as $ok) {
    t("通す：$ok", R::error($ok), null);
}
foreach (['javascript://%0Aalert(1)', 'JavaScript:alert(1)', 'data:text/html,<b>', 'vbscript:msgbox', 'file:///C:/Windows', 'ms-msdt:/id', 'search-ms:query=x', 'about:blank', 'blob:https://x'] as $ng) {
    t("拒否：$ng", R::is_allowed($ng), false);
}
t('http は「リンク先URL」へ案内', str_contains((string) R::error('https://teams.microsoft.com/'), 'リンク先URL'), true);
t('空白を含むと拒否', R::is_allowed('java script:alert(1)'), false);
t('先頭の空白も拒否', R::is_allowed(' javascript:alert(1)'), false);
t('タブ入りの偽装も拒否', R::is_allowed("java\tscript:alert(1)"), false);
t('引用符を含むと拒否', R::is_allowed('msteams://"><script>'), false);
t('コロンが無いと拒否', R::is_allowed('msteams'), false);
t('数字で始まると拒否', R::is_allowed('1app://'), false);
t('100 文字を超えると拒否', R::is_allowed('a://' . str_repeat('x', 97)), false);
t('危険な形式の文言', R::error('javascript:alert(1)'), '「javascript:」で始まるアドレスは、安全のため登録できません。');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
