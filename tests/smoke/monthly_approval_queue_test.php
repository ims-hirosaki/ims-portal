<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['Attendance/MonthlySummaryCalculator', 'Attendance/MonthlyApprovalQueueCalculator'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/$c.php"; }
use IMS\Module\Attendance\MonthlyApprovalQueueCalculator as Q;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// 4=確認者（承認者）、5=人事管理担当者
$rows = [
    ['user_id' => 10, 'status' => 'submitted', 'first_id' => 4, 'first_ok' => true],   // 4 の担当
    ['user_id' => 11, 'status' => 'submitted', 'first_id' => 4, 'first_ok' => true],   // 4 の担当
    ['user_id' => 12, 'status' => 'submitted', 'first_id' => 7, 'first_ok' => true],   // 別の確認者の担当
    ['user_id' => 13, 'status' => 'submitted', 'first_id' => 0, 'first_ok' => false],  // 確認者なし → 人事
    ['user_id' => 14, 'status' => 'submitted', 'first_id' => 8, 'first_ok' => false],  // 確認者が承認できない → 人事
    ['user_id' => 15, 'status' => 'checked',   'first_id' => 4, 'first_ok' => true],   // 最終承認待ち → 人事
    ['user_id' => 4,  'status' => 'submitted', 'first_id' => 0, 'first_ok' => false],  // 確認者本人の月
    ['user_id' => 5,  'status' => 'checked',   'first_id' => 4, 'first_ok' => true],   // 人事本人の月
];
t('確認者：担当の提出済みだけ', Q::pending_count($rows, 4, true, false), 2);
t('人事：チェック済み＋確認者がいない・承認できない提出済み（自分の月は除く）', Q::pending_count($rows, 5, true, true), 4);
t('別の確認者', Q::pending_count($rows, 7, true, false), 1);
t('承認者でなければ0', Q::pending_count($rows, 4, false, false), 0);
t('空', Q::pending_count([], 4, true, true), 0);
t('タイルのバッジ', [Q::tile_badge(0), Q::tile_badge(3)], [null, ['text' => '承認待ち 3', 'tone' => 'warning']]);

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
