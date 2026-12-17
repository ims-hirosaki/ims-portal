<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
// 5e 申請種別の保存・追加（実DB。TypeRepository）：並び順・名前・有効/無効、追加は末尾に custom_N、失敗時は元のまま
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF); // 本物の $wpdb と同じく、SQLの失敗は例外ではなく false で返す
class TypeTestWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new TypeTestWpdb;
foreach (['Schema', 'ApprovalTypeCatalog', 'Seeder', 'RouteRepository', 'TypeRepository'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\RouteRepository;
use IMS\Module\Approval\TypeRepository as T;
use IMS\Module\Approval\Seeder;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$wpdb->query('DELETE FROM wp_approval_types');
Seeder::seed_types();
$types = RouteRepository::types();
$ids = array_column($types, 'id', 'type_code');

// 一覧の保存：残業を先頭へ・有給の名前を変えて無効に
$rows = [['id' => $ids['overtime'], 'type_name' => '残業申請', 'is_active' => 1, 'sort_order' => 1], ['id' => $ids['paid_leave'], 'type_name' => '年休申請', 'is_active' => 0, 'sort_order' => 2]];
$o = 3; foreach (['late_early', 'expense', 'business_trip', 'trip_allowance'] as $c) { $rows[] = ['id' => $ids[$c], 'type_name' => $types[array_search($c, array_column($types, 'type_code'))]['type_name'], 'is_active' => 1, 'sort_order' => $o++]; }
t('一覧を保存できる', T::save_list($rows), true);
$after = RouteRepository::types();
t('並び順が変わる', array_column($after, 'type_code'), ['overtime', 'paid_leave', 'late_early', 'expense', 'business_trip', 'trip_allowance']);
t('名前と有効/無効が変わり、コードは変わらない', [$after[1]['type_code'], $after[1]['type_name'], $after[1]['is_active']], ['paid_leave', '年休申請', 0]);

// 追加
$id = T::add('備品購入申請');
t('追加すると末尾・有効・custom_1', [is_int($id), end(RouteRepository::types())['type_code'], end(RouteRepository::types())['type_name'], end(RouteRepository::types())['is_active'], end(RouteRepository::types())['sort_order']], [true, 'custom_1', '備品購入申請', 1, 7]);
T::add('研修参加申請');
t('2つ目は custom_2', end(RouteRepository::types())['type_code'], 'custom_2');

// 失敗したら元のまま（2行目の名前が長すぎて保存できない）
$before = RouteRepository::types();
$bad = [['id' => $ids['overtime'], 'type_name' => '変更', 'is_active' => 0, 'sort_order' => 1], ['id' => $ids['paid_leave'], 'type_name' => str_repeat('あ', 200), 'is_active' => 1, 'sort_order' => 2]];
t('途中で失敗すると保存しない', T::save_list($bad), false);
t('失敗したときは前のまま', RouteRepository::types(), $before);

$wpdb->query('DELETE FROM wp_approval_types');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
