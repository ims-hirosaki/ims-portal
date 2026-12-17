<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 5c 稟議のステータス遷移と操作の権限（05 §3.2。ApprovalStateMachine）
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalStateMachine.php';
use IMS\Module\Approval\ApprovalStateMachine as S;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$ap = fn(string $status, int $step = 1, int $total = 2) => ['status' => $status, 'current_step' => $step, 'total_steps' => $total, 'applicant_id' => 10];
$res = fn(array $r) => $r['ok'] ? [$r['status'], $r['current_step'], $r['log_action']] : $r['code'];
// 申請者 10・承認者 20（ステップ1）→ 30（ステップ2）・人事 90

// 提出
t('下書きを本人が提出 → 審査中・ステップ1', $res(S::decide('submit', $ap('draft'), 10, null, false)), ['pending', 1, 'submitted']);
t('差し戻しを再提出 → ステップ1からやり直し', $res(S::decide('submit', $ap('rejected', 2), 10, null, false)), ['pending', 1, 'submitted']);
t('他人は提出できない（人事でも）', $res(S::decide('submit', $ap('draft'), 90, null, true)), 'forbidden');
foreach (['pending', 'confirmed', 'dismissed', 'withdrawn', 'cancelled'] as $st) {
    t("$st からは提出できない", $res(S::decide('submit', $ap($st), 10, null, false)), 'invalid_status');
}

// 承認
t('ステップ1の承認者が承認 → ステップ2へ', $res(S::decide('approve', $ap('pending', 1), 20, 20, false)), ['pending', 2, 'step_approved']);
t('最終ステップの承認者が承認 → 決裁完了', $res(S::decide('approve', $ap('pending', 2), 30, 30, false)), ['confirmed', 2, 'final_approved']);
t('1段のルートは最初の承認で決裁完了', $res(S::decide('approve', $ap('pending', 1, 1), 20, 20, false)), ['confirmed', 1, 'final_approved']);
t('承認のコメントは任意', $res(S::decide('approve', $ap('pending', 1), 20, 20, false, '')), ['pending', 2, 'step_approved']);
t('現在の承認者でなければ承認できない（次のステップの人）', $res(S::decide('approve', $ap('pending', 1), 30, 20, false)), 'forbidden');
t('人事でも代理承認はできない', $res(S::decide('approve', $ap('pending', 1), 90, 20, true)), 'forbidden');
t('承認者が分からない申請は誰も承認できない', $res(S::decide('approve', $ap('pending', 1), 20, null, false)), 'forbidden');
t('本人は自分の申請を承認できない', $res(S::decide('approve', $ap('pending', 1), 10, 10, false)), 'self_approval');
foreach (['draft', 'rejected', 'confirmed', 'dismissed', 'withdrawn', 'cancelled'] as $st) {
    t("$st は承認できない", $res(S::decide('approve', $ap($st), 20, 20, false)), 'invalid_status');
}

// 差し戻し・却下
t('差し戻し → 差し戻し（ステップはそのまま）', $res(S::decide('reject', $ap('pending', 2), 30, 30, false, '日付を直してください')), ['rejected', 2, 'rejected']);
t('差し戻しはコメント必須', $res(S::decide('reject', $ap('pending', 1), 20, 20, false, '')), 'comment_required');
t('空白だけのコメントは不可', $res(S::decide('reject', $ap('pending', 1), 20, 20, false, "　 \n")), 'comment_required');
t('却下 → 却下', $res(S::decide('dismiss', $ap('pending', 1), 20, 20, false, '対象外です')), ['dismissed', 1, 'dismissed']);
t('却下はコメント必須', $res(S::decide('dismiss', $ap('pending', 1), 20, 20, false, '')), 'comment_required');
t('他人は差し戻せない', $res(S::decide('reject', $ap('pending', 1), 30, 20, false, 'x')), 'forbidden');

// 取り下げ
t('審査中を本人が取り下げ', $res(S::decide('withdraw', $ap('pending', 2), 10, 30, false)), ['withdrawn', 2, 'withdrawn']);
t('差し戻しを本人が取り下げ', $res(S::decide('withdraw', $ap('rejected'), 10, null, false, '')), ['withdrawn', 1, 'withdrawn']);
t('取り下げのコメントは任意', S::decide('withdraw', $ap('pending'), 10, 20, false, '')['ok'], true);
t('承認者は取り下げできない', $res(S::decide('withdraw', $ap('pending'), 20, 20, false)), 'forbidden');
foreach (['draft', 'confirmed', 'dismissed', 'withdrawn', 'cancelled'] as $st) {
    t("$st は取り下げできない", $res(S::decide('withdraw', $ap($st), 10, null, false)), 'invalid_status');
}

// 管理者取消
t('決裁完了を人事が取消', $res(S::decide('cancel', $ap('confirmed', 2), 90, null, true, '日付誤り')), ['cancelled', 2, 'cancelled']);
t('取消はコメント必須', $res(S::decide('cancel', $ap('confirmed'), 90, null, true, '')), 'comment_required');
t('人事でなければ取消できない（承認者・本人）', [$res(S::decide('cancel', $ap('confirmed'), 30, null, false, 'x')), $res(S::decide('cancel', $ap('confirmed'), 10, null, false, 'x'))], ['forbidden', 'forbidden']);
t('審査中は取消できない', $res(S::decide('cancel', $ap('pending'), 90, null, true, 'x')), 'invalid_status');

t('定義に無い操作', $res(S::decide('delete', $ap('draft'), 10, null, false)), 'invalid_action');

// ボタンを出す判定
t('申請者・審査中：取り下げだけ', S::allowed_actions($ap('pending'), 10, 20, false), ['withdraw']);
t('現在の承認者・審査中：承認・差し戻し・却下', S::allowed_actions($ap('pending'), 20, 20, false), ['approve', 'reject', 'dismiss']);
t('次のステップの承認者：何もできない', S::allowed_actions($ap('pending'), 30, 20, false), []);
t('申請者・差し戻し：提出・取り下げ', S::allowed_actions($ap('rejected'), 10, null, false), ['submit', 'withdraw']);
t('申請者・下書き：提出', S::allowed_actions($ap('draft'), 10, null, false), ['submit']);
t('人事・決裁完了：取消', S::allowed_actions($ap('confirmed'), 90, null, true), ['cancel']);
t('却下・取り下げ・管理者取消は誰も何もできない', [S::allowed_actions($ap('dismissed'), 10, null, true), S::allowed_actions($ap('withdrawn'), 10, null, true), S::allowed_actions($ap('cancelled'), 90, null, true)], [[], [], []]);

// 編集・表示名
t('編集できるのは下書き・差し戻し', array_values(array_filter(S::STATUSES, [S::class, 'is_editable'])), ['draft', 'rejected']);
t('表示名', array_map([S::class, 'label'], S::STATUSES), ['下書き', '審査中', '差し戻し', '却下', '取り下げ', '決裁完了', '管理者取消']);

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
