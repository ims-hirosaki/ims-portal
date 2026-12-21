<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/EmploymentStatusTransition.php';
use IMS\Module\User\EmploymentStatusTransition as T;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A10：退職になるときは退職処理
t('在籍 → 退職', T::action('在籍', '退職'), T::RETIRE);
t('休職 → 退職', T::action('休職', '退職'), T::RETIRE);
t('未設定（新規・古いデータ）→ 退職', T::action('', '退職'), T::RETIRE);

// A10：退職から戻るときは復職処理
t('退職 → 在籍', T::action('退職', '在籍'), T::REINSTATE);
t('退職 → 休職', T::action('退職', '休職'), T::REINSTATE);

// それ以外は何もしない
t('退職 → 退職（もう退職済み）', T::action('退職', '退職'), T::NONE);
t('在籍 → 休職', T::action('在籍', '休職'), T::NONE);
t('在籍 → 在籍', T::action('在籍', '在籍'), T::NONE);
t('CSV の空欄（変えない）は、退職済みでも何もしない', T::action('退職', ''), T::NONE);
t('CSV の空欄（変えない）は、在籍でも何もしない', T::action('在籍', ''), T::NONE);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
