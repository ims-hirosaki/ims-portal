<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
// 5d 承認ルートの保存（実DB。RouteRepository）：入れ直し・有効/無効・他の種別に触れない・失敗時は元のまま
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF); // 本物の $wpdb と同じく、SQLの失敗は例外ではなく false で返す
$wpdb = new MiniWpdb;
foreach (['Schema', 'ApprovalTypeCatalog', 'Seeder', 'RouteRepository'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\RouteRepository as R;
use IMS\Module\Approval\Seeder;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$wpdb->query('DELETE FROM wp_approval_types'); $wpdb->query('DELETE FROM wp_approval_routes');
Seeder::seed_types();
$types = R::types();
t('種別は並び順で6件', array_column($types, 'type_code'), ['paid_leave', 'late_early', 'expense', 'overtime', 'business_trip', 'trip_allowance']);
$pl = $types[0]['id']; $ot = $types[3]['id'];
t('最初はルートが無い', [R::route_for_type($pl), R::all_routes()], [[], []]);
t('種別の存在確認', [R::type_exists($pl), R::type_exists(99999)], [true, false]);

$s = fn(int $n, string $type, ?int $u = null) => ['step_order' => $n, 'approver_type' => $type, 'approver_user_id' => $u];
t('保存できる', R::save($pl, [$s(1, 'first_approver'), $s(2, 'specific_user', 20), $s(3, 'final_approver')], true), true);
t('読み戻せる', R::route_for_type($pl), [$s(1, 'first_approver'), $s(2, 'specific_user', 20), $s(3, 'final_approver')]);
R::save($ot, [$s(1, 'final_approver')], true);
t('入れ直すと前のステップは残らない', [R::save($pl, [$s(1, 'final_approver')], true), R::route_for_type($pl)], [true, [$s(1, 'final_approver')]]);
t('他の種別のルートは変わらない', R::route_for_type($ot), [$s(1, 'final_approver')]);
t('全種別をまとめて読める', array_keys(R::all_routes()), [$pl, $ot]);
t('0件で保存すると空になる', [R::save($pl, [], true), R::route_for_type($pl)], [true, []]);

R::save($ot, [$s(1, 'final_approver')], false);
t('使わないにすると種別が無効になる', (int) $wpdb->get_var("SELECT is_active FROM wp_approval_types WHERE id = $ot"), 0);
R::save($ot, [$s(1, 'final_approver')], true);
t('使うに戻せる', (int) $wpdb->get_var("SELECT is_active FROM wp_approval_types WHERE id = $ot"), 1);

// 途中で失敗したら元のまま（不正な approver_type は enum で拒否される）
$ok = R::save($ot, [$s(1, 'first_approver'), $s(2, 'boss')], false);
t('途中で失敗すると保存しない', $ok, false);
t('失敗したときは前のルート・有効のまま', [R::route_for_type($ot), (int) $wpdb->get_var("SELECT is_active FROM wp_approval_types WHERE id = $ot")], [[$s(1, 'final_approver')], 1]);

$wpdb->query('DELETE FROM wp_approval_types'); $wpdb->query('DELETE FROM wp_approval_routes');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
