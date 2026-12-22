<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Support/Google/ChatText.php';
use IMS\Support\Google\ChatText as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
t('全員の呼び出し', C::escape('<users/all> 至急'), '＜users/all＞ 至急');
t('別の文字に見せたリンク', C::escape('<https://evil.example|承認はこちら>'), '＜https://evil.example|承認はこちら＞');
t('飾りの記号', C::escape('*太字* _斜体_ ~取消~ `固定` ```枠```'), '＊太字＊ ＿斜体＿ ～取消～ ｀固定｀ ｀｀｀枠｀｀｀');
t('英字の飾り', C::escape('*bold* _it_'), '＊bold＊ ＿it＿');
t('メールアドレス・URL・計算の記号はそのまま', C::escape('taro_yamada@example.com https://example.com/a_b?x=1 3*4'), 'taro_yamada@example.com https://example.com/a_b?x=1 3*4');
t('ふつうの日本語は変えない', C::escape('弘前文具店（本店）〜 3,300円・A4'), '弘前文具店（本店）〜 3,300円・A4');
t('改行は残し、制御文字と並びを逆にする文字は取る', C::escape("a\r\nb\x07\u{202E}c"), "a\nbc");
t('line は1行にまとめる', C::line(" 店\n\n【稟議】　全員へ "), '店 【稟議】 全員へ');
t('空・壊れた文字でも止まらない', [C::escape(''), C::line("\xff")], ['', '']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
