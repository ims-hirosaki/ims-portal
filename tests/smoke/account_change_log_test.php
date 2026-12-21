<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/AccountChangeLog.php';
use IMS\Module\User\AccountChangeLog as L;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$b = ['email' => 'staff1@example.com', 'auth_type' => 'password'];
t('変わっていなければ空', L::diff($b, $b), []);
t('メールの大文字・小文字だけの違いは変更でない', L::diff($b, ['email' => 'Staff1@Example.com', 'auth_type' => 'password']), []);
t('メールの変更', L::diff($b, ['email' => 'new@example.com', 'auth_type' => 'password']),
    [['field' => 'email', 'before' => 'staff1@example.com', 'after' => 'new@example.com']]);
$both = L::diff($b, ['email' => 'staff1@ims-hirosaki.com', 'auth_type' => 'google_sso']);
t('メールと認証方式の両方', array_column($both, 'field'), ['email', 'auth_type']);

$old = [['at' => '2026-12-01 09:00:00', 'by' => 1, 'source' => 'CSV取り込み', 'field' => 'email', 'before' => 'a@x', 'after' => 'b@x']];
$log = L::append($old, $both, '2026-12-21 10:00:00', 7, 'CSV取り込み');
t('追記：古い行はそのまま', $log[0], $old[0]);
t('追記：件数', count($log), 3);
t('追記：中身', $log[2], ['at' => '2026-12-21 10:00:00', 'by' => 7, 'source' => 'CSV取り込み', 'field' => 'auth_type', 'before' => 'password', 'after' => 'google_sso']);
t('変更なしなら履歴は変わらない', L::append($old, [], '2026-12-21 10:00:00', 7, 'CSV取り込み'), $old);
t('壊れた行は捨てる', L::append(['x', $old[0]], [], 'now', 1, 's'), $old);

t('表示：メール', L::describe($log[1]), 'メールアドレス：staff1@example.com → staff1@ims-hirosaki.com');
t('表示：認証方式は平易な言葉', L::describe($log[2]), 'ログイン方法：ID・パスワード → Googleアカウント');
t('表示：空は（なし）', L::describe(['field' => 'email', 'before' => '', 'after' => 'a@x']), 'メールアドレス：（なし） → a@x');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
