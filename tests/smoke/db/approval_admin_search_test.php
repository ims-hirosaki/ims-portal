<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
// 5l-1 稟議管理画面の一覧・サマリー（実DB。ApprovalRepository::admin_search・admin_summary・rollback_snapshot）
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class AdmWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new AdmWpdb;
foreach (['Schema', 'ApprovalTypeCatalog', 'ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalRepository'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalRepository as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tables = ['wp_approval_types', 'wp_approvals', 'wp_approval_meta'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'paid_leave', 'type_name' => '有給休暇申請']); $pl = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'overtime', 'type_name' => '残業申請']); $ot = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'business_trip', 'type_name' => '出張申請']); $bt = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'trip_allowance', 'type_name' => '出張手当申請']); $ta = $wpdb->insert_id;
$app = function (int $user, int $type, string $status, string $submitted, array $meta, ?string $confirmed = null) use ($wpdb): int {
  $wpdb->insert('wp_approvals', ['user_id' => $user, 'approval_type_id' => $type, 'status' => $status, 'submitted_at' => $status === 'draft' ? null : $submitted, 'confirmed_at' => $confirmed]);
  $id = $wpdb->insert_id;
  foreach ($meta as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
  return $id;
};
$a = $app(10, $pl, 'confirmed', '2026-12-01 09:00:00', ['leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-26', '_rollback_snapshot' => '{"v":1}'], '2026-12-02 10:00:00');
$b = $app(10, $ot, 'pending', '2026-12-05 09:00:00', ['target_date' => '2026-12-05']);
$c = $app(11, $bt, 'rejected', '2026-12-06 09:00:00', ['trip_start_date' => '2027-01-10', 'trip_end_date' => '2027-01-12']);
$d = $app(11, $ta, 'cancelled', '2026-11-20 09:00:00', ['period_start' => '2026-11-01', 'period_end' => '2026-11-30'], '2026-11-21 09:00:00');
$app(10, $pl, 'draft', '', ['leave_start_date' => '2026-12-24']);
$e = $app(12, $ot, 'pending', '2026-12-07 09:00:00', ['target_date' => '2026-12-31']);
$f0 = ['type_id' => 0, 'status' => '', 'user_id' => 0, 'from' => '', 'to' => ''];
$ids = fn(array $r) => array_map('intval', array_column($r['rows'], 'id'));

$r = R::admin_search($f0, 50, 0);
t('下書きは出さない・提出日の新しい順', [$ids($r), $r['total']], [[$e, $c, $b, $a, $d], 5]);
t('種類・名前・反映済みの印つき', [$r['rows'][3]['type_name'], $r['rows'][3]['type_code'], (int) $r['rows'][3]['has_snapshot'], (int) $r['rows'][0]['has_snapshot']], ['有給休暇申請', 'paid_leave', 1, 0]);
t('種類で絞る', $ids(R::admin_search(['type_id' => $ot] + $f0, 50, 0)), [$e, $b]);
t('ステータスで絞る', $ids(R::admin_search(['status' => 'pending'] + $f0, 50, 0)), [$e, $b]);
t('申請者で絞る', $ids(R::admin_search(['user_id' => 11] + $f0, 50, 0)), [$c, $d]);
t('対象期間：重なるもの（有給の期間・対象日）', $ids(R::admin_search(['from' => '2026-12-25', 'to' => '2026-12-31'] + $f0, 50, 0)), [$e, $a]);
t('対象期間：出張の期間', $ids(R::admin_search(['from' => '2027-01-11', 'to' => ''] + $f0, 50, 0)), [$c]);
t('対象期間：手当の対象期間', $ids(R::admin_search(['from' => '2026-11-15', 'to' => '2026-11-15'] + $f0, 50, 0)), [$d]);
t('組み合わせ', $ids(R::admin_search(['type_id' => $ot, 'user_id' => 10, 'from' => '2026-12-01', 'to' => '2026-12-10', 'status' => 'pending'], 50, 0)), [$b]);
$p = R::admin_search($f0, 2, 2);
t('ページ送り（件数は全体）', [$ids($p), $p['total']], [[$b, $a], 5]);
t('サマリー', R::admin_summary('2026-12-01 00:00:00', '2027-01-01 00:00:00'), ['pending' => 2, 'rejected' => 1, 'confirmed_this_month' => 1, 'cancelled' => 1]);
t('サマリー：先月の決裁は今月に数えない', R::admin_summary('2026-11-01 00:00:00', '2026-12-01 00:00:00')['confirmed_this_month'], 1);
t('反映の記録を読む', [R::rollback_snapshot($a), R::rollback_snapshot($b)], ['{"v":1}', null]);

foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
