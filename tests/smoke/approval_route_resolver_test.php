<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 5c 提出時点の承認者の並びの決定（05 §2.2・§8.2。ApprovalRouteResolver）
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalRouteResolver.php';
use IMS\Module\Approval\ApprovalRouteResolver as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$all = fn(int $id): bool => true;
$retired = fn(int $id): bool => $id !== 99; // 99 は退職者
$route = fn(array ...$rows) => array_map(fn($r) => ['step_order' => $r[0], 'approver_type' => $r[1], 'approver_user_id' => $r[2] ?? null], $rows);
$std = $route([1, 'first_approver'], [2, 'final_approver']);

// 基本：確認者 → 最終管理者
$r = R::resolve($std, 10, 20, 30, $all);
t('2段のルートが決まる', [$r['ok'], $r['total_steps'], R::approvers($r['steps'])], [true, 2, [20, 30]]);
t('ステップの記録', $r['steps'], [['order' => 1, 'type' => 'first_approver', 'approver_id' => 20, 'skipped' => false], ['order' => 2, 'type' => 'final_approver', 'approver_id' => 30, 'skipped' => false]]);
t('step_order の順に並べ直す', R::approvers(R::resolve(array_reverse($std), 10, 20, 30, $all)['steps']), [20, 30]);
t('step_order は文字列でもよい（DBの行）', R::resolve([['step_order' => '1', 'approver_type' => 'specific_user', 'approver_user_id' => '40']], 10, null, null, $all)['steps'][0]['approver_id'], 40);

// 特定ユーザー
$r = R::resolve($route([1, 'first_approver'], [2, 'specific_user', 40], [3, 'final_approver']), 10, 20, 30, $all);
t('特定ユーザーを含む3段', R::approvers($r['steps']), [20, 40, 30]);

// ルートが無い
$r = R::resolve([], 10, 20, 30, $all);
t('ルートが無ければ提出させない', [$r['ok'], $r['code']], [false, 'no_route']);

// 承認者が決まらない
$r = R::resolve($std, 10, null, 30, $all);
t('確認者が未設定なら提出させない', [$r['ok'], $r['code'], $r['step']], [false, 'approver_missing', 1]);
t('メッセージに何番目・誰かが入る', str_contains($r['message'], '1 番目') && str_contains($r['message'], '確認者'), true);
$r = R::resolve($std, 10, 20, null, $all);
t('最終管理者が未設定なら提出させない', [$r['code'], $r['step']], ['approver_missing', 2]);
$r = R::resolve($std, 10, 20, 99, $retired);
t('承認者が退職済みなら提出させない', [$r['code'], $r['step']], ['approver_missing', 2]);
$r = R::resolve($route([1, 'specific_user', null]), 10, 20, 30, $all);
t('特定ユーザーの指名が空なら提出させない', $r['code'], 'approver_missing');
$r = R::resolve($route([1, 'specific_user', 0]), 10, 20, 30, $all);
t('ユーザーID 0 は承認者にしない', $r['code'], 'approver_missing');
$r = R::resolve($route([1, 'boss']), 10, 20, 30, $all);
t('定義に無い承認者の種類は提出させない', $r['code'], 'invalid_route');

// 本人のステップは飛ばす
$r = R::resolve($std, 30, 20, 30, $all);
t('最終管理者本人の申請：最終ステップを飛ばして1段', [$r['ok'], $r['total_steps'], R::approvers($r['steps'])], [true, 1, [20]]);
t('飛ばしたステップは記録に残る', array_column($r['steps'], 'skipped'), [false, true]);
$r = R::resolve($std, 20, 20, 30, $all);
t('確認者本人の申請：最初のステップを飛ばす', [$r['total_steps'], R::approvers($r['steps']), R::approver_at($r['steps'], 1)], [1, [30], 30]);
$r = R::resolve($std, 10, 30, 30, $all);
t('確認者と最終管理者が同じ人なら2回承認する（飛ばさない）', R::approvers($r['steps']), [30, 30]);
$r = R::resolve($std, 20, 20, 20, $all);
t('全員が本人なら提出させない', [$r['ok'], $r['code']], [false, 'all_self']);
$r = R::resolve($std, 20, 20, null, $all);
t('本人のステップがあっても、決まらないステップがあれば提出させない', $r['code'], 'approver_missing');

// 現在のステップの承認者
$steps = R::resolve($route([1, 'first_approver'], [2, 'specific_user', 10], [3, 'final_approver']), 10, 20, 30, $all)['steps'];
t('飛ばしたステップを数えずに current_step で引く', [R::approver_at($steps, 1), R::approver_at($steps, 2), R::approver_at($steps, 3), R::approver_at($steps, 0)], [20, 30, null, null]);

// スナップショット
$json = R::encode_snapshot($steps);
t('記録して読み戻せる', R::decode_snapshot($json), $steps);
t('空・壊れた記録は null', [R::decode_snapshot(null), R::decode_snapshot(''), R::decode_snapshot('{x'), R::decode_snapshot('{"version":2,"steps":[]}'), R::decode_snapshot('{"version":1,"steps":[]}')], [null, null, null, null, null]);
t('承認者の種類が不正な記録は null', R::decode_snapshot('{"version":1,"steps":[{"order":1,"type":"boss","approver_id":3}]}'), null);

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
