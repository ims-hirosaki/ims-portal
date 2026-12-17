<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5h 承認者向け画面の判定（ApprovalReviewCalculator）：承認待ちの絞り込み・詳細を見てよい人・承認後に誰へ回るか
define('ABSPATH', '/');
$root = dirname(__DIR__, 2);
foreach (['ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalReviewCalculator'] as $c) require "$root/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalReviewCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// 4 → (本人2は省略) → 5 → 6
$steps = [['order' => 1, 'type' => 'first_approver', 'approver_id' => 4, 'skipped' => false], ['order' => 2, 'type' => 'specific_user', 'approver_id' => 2, 'skipped' => true],
          ['order' => 3, 'type' => 'final_approver', 'approver_id' => 5, 'skipped' => false], ['order' => 4, 'type' => 'specific_user', 'approver_id' => 6, 'skipped' => false]];
$rows = [
  ['id' => 1, 'status' => 'pending', 'current_step' => 1, 'steps' => $steps],
  ['id' => 2, 'status' => 'pending', 'current_step' => '2', 'steps' => $steps],
  ['id' => 3, 'status' => 'rejected', 'current_step' => 1, 'steps' => $steps],
  ['id' => 4, 'status' => 'pending', 'current_step' => 1, 'steps' => null],
  ['id' => 5, 'status' => 'pending', 'current_step' => 3, 'steps' => $steps],
];
t('承認待ち：現在のステップの承認者だけ（4）', array_column(C::assigned_to($rows, 4), 'id'), [1]);
t('承認待ち：省略したステップは数えない（ステップ2＝5）', array_column(C::assigned_to($rows, 5), 'id'), [2]);
t('承認待ち：最後のステップ（6）', array_column(C::assigned_to($rows, 6), 'id'), [5]);
t('承認待ち：省略された本人には来ない', C::assigned_to($rows, 2), []);
t('承認待ち：審査中以外・記録の無い申請は出ない', array_column(C::assigned_to($rows, 4), 'id'), [1]);

t('詳細：ルートに入っている人は見られる', [C::can_view($steps, 4), C::can_view($steps, 5), C::can_view($steps, 6)], [true, true, true]);
t('詳細：省略された人・ルート外の人・記録なしは見られない', [C::can_view($steps, 2), C::can_view($steps, 9), C::can_view(null, 4)], [false, false, false]);

t('承認後：次の人とステップ', C::after_approve($steps, 1, 3), ['is_final' => false, 'next_approver_id' => 5, 'next_step' => 2]);
t('承認後：最後のステップなら決裁完了', C::after_approve($steps, 3, 3), ['is_final' => true, 'next_approver_id' => null, 'next_step' => null]);

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
