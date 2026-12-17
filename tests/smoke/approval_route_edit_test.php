<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 5d 承認ルート設定画面の入力チェックと整形（05 §5.4・§2.2。RouteEditCalculator）
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalRouteResolver.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/RouteEditCalculator.php';
use IMS\Module\Approval\RouteEditCalculator as E;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$sel = fn(int $id): bool => in_array($id, [20, 30], true); // 指名できるのは 20・30
$msg = fn(array $r) => $r['ok'] ? 'ok' : $r['message'];

$r = E::normalize(['first_approver', 'specific_user', 'final_approver'], ['', '20', ''], $sel);
t('3段を整形（番号は1から・確認者/最終管理者はユーザーIDを持たない）', $r, ['ok' => true, 'steps' => [
    ['step_order' => 1, 'approver_type' => 'first_approver', 'approver_user_id' => null],
    ['step_order' => 2, 'approver_type' => 'specific_user', 'approver_user_id' => 20],
    ['step_order' => 3, 'approver_type' => 'final_approver', 'approver_user_id' => null],
]]);
t('確認者のステップで人が選ばれていても保存しない', E::normalize(['first_approver'], ['30'], $sel)['steps'][0]['approver_user_id'], null);
t('添字が飛んでいても（画面で削除）順に番号を振り直す', array_column(E::normalize([3 => 'final_approver', 7 => 'first_approver'], [3 => '', 7 => ''], $sel)['steps'], 'step_order'), [1, 2]);
t('ステップ0件も保存できる', E::normalize([], [], $sel), ['ok' => true, 'steps' => []]);
t('送られてこない（全部削除）も0件', E::normalize(null, null, $sel), ['ok' => true, 'steps' => []]);

t('種類が不正', $msg(E::normalize(['boss'], [''], $sel)), '1 番目のステップの承認者の種類を選んでください。');
t('種類が配列などは不正', E::normalize([['x']], [''], $sel)['ok'], false);
t('指名する人が未選択', $msg(E::normalize(['first_approver', 'specific_user'], ['', ''], $sel)), '2 番目のステップで、指名する人を選んでください。');
t('数字でないユーザーID', E::normalize(['specific_user'], ['20abc'], $sel)['ok'], false);
t('指名できない人（退職・権限なし）', str_contains($msg(E::normalize(['specific_user'], ['99'], $sel)), '指名できません'), true);
t('入力が配列でない', E::normalize('first_approver', [], $sel)['ok'], false);
t('上限 ' . E::MAX_STEPS . ' 段まで', E::normalize(array_fill(0, E::MAX_STEPS, 'first_approver'), [], $sel)['ok'], true);
t('上限を超えると保存しない', E::normalize(array_fill(0, E::MAX_STEPS + 1, 'first_approver'), [], $sel)['ok'], false);
t('画面の種類名（§5.4）', array_values(E::TYPE_LABELS), ['申請者の確認者（直属上長）', '申請者の最終管理者', '特定の人を指名']);

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
