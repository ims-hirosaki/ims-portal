<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Support/ApproverRoleCheck.php';
use IMS\Support\ApproverRoleCheck as A;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$ok = ['name' => '上長 太郎', 'has_cap' => true, 'retired' => false];
t('必要な権限', [A::required_cap(A::FIRST), A::required_cap(A::FINAL)], ['ims_approve', 'ims_manage_users']);
t('承認できる確認者は null', A::problem(A::FIRST, $ok), null);
t('承認できる最終承認者は null', A::problem(A::FINAL, $ok), null);
t('確認者が一般社員', A::problem(A::FIRST, ['name' => 'テスト 課長', 'has_cap' => false, 'retired' => false]),
    '確認者のテスト 課長さんは、権限グループが「承認者」以上ではないため、このままでは承認できません。テスト 課長さんの編集画面で、権限グループを「承認者」以上に変えてください。');
t('最終承認者が人事管理担当者未満', A::problem(A::FINAL, ['name' => 'テスト 部長', 'has_cap' => false, 'retired' => false]),
    '最終承認者のテスト 部長さんは、権限グループが「人事管理担当者」以上ではないため、このままでは承認できません。テスト 部長さんの編集画面で、権限グループを「人事管理担当者」以上に変えてください。');
t('退職者', A::problem(A::FIRST, ['name' => '元 上長', 'has_cap' => true, 'retired' => true]),
    '確認者の元 上長さんは退職しているため、承認できません。別の確認者を設定してください。');
t('ユーザーが無い', A::problem(A::FINAL, null), '最終承認者に設定された社員が見つかりません。設定し直してください。');

t('一覧の印：承認できるなら null', A::short_problem(A::FIRST, $ok), null);
t('一覧の印：権限不足', [A::short_problem(A::FIRST, ['name' => 'x', 'has_cap' => false, 'retired' => false]), A::short_problem(A::FINAL, ['name' => 'x', 'has_cap' => false, 'retired' => false])],
    ['権限グループが「承認者」未満のため承認できません', '権限グループが「人事管理担当者」未満のため承認できません']);
t('一覧の印：退職・不在', [A::short_problem(A::FIRST, ['name' => 'x', 'has_cap' => true, 'retired' => true]), A::short_problem(A::FIRST, null)], ['退職しているため承認できません', '設定された社員が見つかりません']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
