<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5z-4 有給の付与の記録（実DB）：移行時の残日数をまとめて保存・取り込み済みの判定・失敗したら1件も残さない
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
mysqli_report(MYSQLI_REPORT_OFF);
require __DIR__ . '/miniwpdb.php'; $wpdb = new MiniWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
class WP_Error { public $code; function __construct($c, $m = '') { $this->code = $c; } }
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/Schema.php';
require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/GrantRepository.php';
use IMS\Module\PaidLeave\GrantRepository as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$wpdb->query('DELETE FROM wp_ims_paid_leave_grants');

$rows = [
    ['user_id' => 2, 'grant_date' => '2025-04-01', 'expires_on' => '2027-03-31', 'granted_days' => 3.0, 'granted_hours' => 5],
    ['user_id' => 2, 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => 11.0, 'granted_hours' => 0],
    ['user_id' => 3, 'grant_date' => '2026-10-01', 'expires_on' => '2028-09-30', 'granted_days' => 0.5, 'granted_hours' => 0],
];
t('3件保存', R::insert_openings($rows, 9, '2027-03-01 10:00:00'), 3);
$g = R::for_user(2);
t('社員2の付与（古い順）', array_map(fn($r) => [$r['grant_type'], $r['grant_date'], $r['expires_on'], $r['granted_days'], (int) $r['granted_hours'], (int) $r['created_by'], $r['voided_at']], $g), [
    ['opening', '2025-04-01', '2027-03-31', '3.0', 5, 9, null],
    ['opening', '2026-04-01', '2028-03-31', '11.0', 0, 9, null],
]);
t('0.5日も保存できる', R::for_user(3)[0]['granted_days'], '0.5');
$keys = R::active_opening_keys([2, 3, 4]); sort($keys);
t('取り込み済みの「社員|付与日」', $keys, ['2|2025-04-01', '2|2026-04-01', '3|2026-10-01']);
$wpdb->query("UPDATE wp_ims_paid_leave_grants SET voided_at = '2027-03-02 00:00:00' WHERE user_id = 3");
t('取り消したものは数えない', R::active_opening_keys([3]), []);
t('社員の指定が無ければ空', R::active_opening_keys([]), []);

// 途中で失敗したら1件も残さない（付与日が日付でない行で INSERT を失敗させる）
$before = (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_ims_paid_leave_grants');
$wpdb->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
$bad = [['user_id' => 4, 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => 1.0, 'granted_hours' => 0], ['user_id' => 4, 'grant_date' => 'x', 'expires_on' => '2028-03-31', 'granted_days' => 1.0, 'granted_hours' => 0]];
$r = R::insert_openings($bad, 9, '2027-03-01 10:00:00');
t('失敗はエラーで返す', $r instanceof WP_Error, true);
t('1件も残さない', (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_ims_paid_leave_grants'), $before);

// 5z-6 追加付与・取消・件数
$wpdb->query("SET SESSION sql_mode = ''");
$wpdb->query('DELETE FROM wp_ims_paid_leave_grants');
t('付与が無ければ0件', R::count_active(), 0);
$id = R::insert_extra(5, ['grant_date' => '2027-01-15', 'expires_on' => '2029-01-14', 'granted_days' => 2.5, 'note' => '創立記念'], 9, '2027-01-10 09:00:00');
$g  = R::find((int) $id);
t('追加付与を保存', [$g['grant_type'], $g['grant_date'], $g['expires_on'], $g['granted_days'], (int) $g['granted_hours'], $g['note'], (int) $g['created_by']], ['extra', '2027-01-15', '2029-01-14', '2.5', 0, '創立記念', 9]);
t('取り消していない件数', R::count_active(), 1);
t('別の社員としては取り消せない', R::void((int) $id, 6, 9, '理由', '2027-01-11 00:00:00'), false);
t('取り消す', R::void((int) $id, 5, 8, '入れ間違い', '2027-01-11 10:00:00'), true);
$g = R::find((int) $id);
t('取り消しの記録（物理削除しない）', [$g['voided_at'], (int) $g['voided_by'], $g['void_reason']], ['2027-01-11 10:00:00', 8, '入れ間違い']);
t('2回目は取り消せない（最初の記録を残す）', [R::void((int) $id, 5, 9, '別の理由', '2027-01-12 00:00:00'), R::find((int) $id)['void_reason']], [false, '入れ間違い']);
t('取り消したら件数に入らない', R::count_active(), 0);
t('見つからない', R::find(999999), null);

// 5z-7 法定の付与（付与しなかった記録も）
$wpdb->query('DELETE FROM wp_ims_paid_leave_grants');
$row = fn($u, $date, $days, $note = null) => ['user_id' => $u, 'grant_date' => $date, 'expires_on' => '2028-12-31', 'granted_days' => $days, 'calculated_days' => 10, 'service_months' => 6, 'weekly_work_days' => 5, 'annual_work_days' => null, 'weekly_work_hours' => 40.0, 'is_proportional' => 0, 'note' => $note];
t('2件まとめて保存', R::insert_statutory([$row(5, '2027-01-01', 10.0), $row(6, '2027-01-01', 0.0, '付与なし：出勤率が8割未満')], 9, '2027-01-05 10:00:00'), 2);
$g = R::for_user(5)[0];
t('法定の付与の根拠', [$g['grant_type'], $g['granted_days'], $g['calculated_days'], (int) $g['service_months'], (int) $g['weekly_work_days'], $g['annual_work_days'], $g['weekly_work_hours'], (int) $g['is_proportional'], $g['note']], ['statutory', '10.0', '10.0', 6, 5, null, '40.00', 0, null]);
t('付与しなかった記録は0日・理由つき', [R::for_user(6)[0]['granted_days'], R::for_user(6)[0]['note']], ['0.0', '付与なし：出勤率が8割未満']);
$r = R::insert_statutory([$row(7, '2027-01-01', 10.0), $row(5, '2027-01-01', 10.0)], 9, '2027-01-05 11:00:00');
t('同じ日に済んでいれば、まとめて取りやめる', [$r instanceof WP_Error ? $r->code : $r, count(R::for_user(7))], ['duplicate', 0]);
R::void((int) $g['id'], 5, 9, '入れ直し', '2027-01-06 00:00:00');
t('取り消したら入れ直せる', R::insert_statutory([$row(5, '2027-01-01', 11.0)], 9, '2027-01-06 10:00:00'), 1);
$wpdb->query("INSERT INTO wp_ims_paid_leave_grants (user_id, grant_type, grant_date, expires_on, granted_days, created_by, created_at) VALUES (8, 'opening', '2027-01-01', '2028-12-31', 3.0, 1, '2027-01-01 00:00:00')");
t('同じ日の移行時の残日数があっても取りやめる', R::insert_statutory([$row(8, '2027-01-01', 10.0)], 9, '2027-01-06 10:00:00') instanceof WP_Error, true);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
