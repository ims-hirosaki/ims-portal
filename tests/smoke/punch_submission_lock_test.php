<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Timecard/PunchService.php';
use IMS\Module\Timecard\PunchService as P;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A5：提出済みの月は、スタッフ本人は打刻を変えられない
t('スタッフ・提出済み → 止める', P::submission_lock(false, true), 'month_submitted');
t('スタッフ・未提出（差し戻し後も含む） → 通す', P::submission_lock(false, false), null);
t('人事・管理者・提出済み → 通す', P::submission_lock(true, true), null);
t('人事・管理者・未提出 → 通す', P::submission_lock(true, false), null);
t('文言は差し戻しを案内する', str_contains(P::MONTH_SUBMITTED_MESSAGE, '差し戻しを依頼'), true);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
