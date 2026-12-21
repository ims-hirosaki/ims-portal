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
t('人事・管理者・提出済み（確認前） → 確認を求める', P::submission_lock(true, true), 'submitted_needs_confirmation');
t('人事・管理者・提出済み（確認済み） → 通す', P::submission_lock(true, true, true), null);
t('スタッフは確認しても通さない', P::submission_lock(false, true, true), 'month_submitted');
t('確認文は数字が変わることを伝える', str_contains(P::SUBMITTED_CONFIRM_MESSAGE, '承認者が確認した数字と変わります'), true);
t('人事・管理者・未提出 → 通す', P::submission_lock(true, false), null);
t('文言は差し戻しを案内する', str_contains(P::MONTH_SUBMITTED_MESSAGE, '差し戻しを依頼'), true);
// A40：打刻画面の「修正」「追加」ボタンを出すか
t('ボタン：未提出 → 出す', P::month_allows_row_actions(false, false, false), true);
t('ボタン：スタッフ・提出済み → 出さない', P::month_allows_row_actions(false, false, true), false);
t('ボタン：人事・提出済み → 出す（押すと確認）', P::month_allows_row_actions(true, false, true), true);
t('ボタン：確定済み → スタッフにも出さない', P::month_allows_row_actions(false, true, false), false);
t('ボタン：確定済み → 人事にも出さない', P::month_allows_row_actions(true, true, false), false);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
