<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
// 5b DB_VERSION 15（実DB）：05 の5表が作られ、型・キーが要件定義書どおり。初期6種別の登録はべき等で、人事の変更を上書きしない
define('ABSPATH', '/');
require __DIR__ . '/miniwpdb.php';
class SchemaTestWpdb extends MiniWpdb { function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'; } }
$wpdb = new SchemaTestWpdb;
require IMS_SMOKE_ROOT . '/src/Module/Approval/Schema.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalTypeCatalog.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/Seeder.php';
use IMS\Module\Approval\Schema;
use IMS\Module\Approval\Seeder;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$db = new mysqli(getenv('IMS_TEST_DB_HOST') ?: 'localhost', getenv('IMS_TEST_DB_USER') ?: 'wp', getenv('IMS_TEST_DB_PASS') ?: 'wp', getenv('IMS_TEST_DB_NAME') ?: 't'); $db->set_charset('utf8mb4');
$col = fn(string $table, string $c) => $db->query("SHOW COLUMNS FROM $table LIKE '$c'")->fetch_assoc();
$keys = function (string $table) use ($db): array { $k = []; foreach ($db->query("SHOW INDEX FROM $table")->fetch_all(MYSQLI_ASSOC) as $r) { $k[$r['Key_name']][] = $r['Column_name']; } return $k; };

// setup.php が Schema::contribute() の DDL で作ったもの
foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs', 'wp_expense_claims'] as $tb) {
    t("$tb がある", (bool) $db->query("SHOW TABLES LIKE '$tb'")->num_rows, true);
}
t('DDLは6本（5m-2 で wp_expense_claims）', count(Schema::contribute([])), 6);
t('経費の記録：月度の列は target_year_month（year_month は予約語）', [$col('wp_expense_claims', 'target_year_month')['Type'], $col('wp_expense_claims', 'year_month')], ['char(7)', null]);
t('経費の記録：種類・取消の印', [$col('wp_expense_claims', 'claim_type')['Type'], $col('wp_expense_claims', 'is_cancelled')['Default']], ["enum('expense','trip_allowance')", '0']);
t('経費の記録：索引', [$keys('wp_expense_claims')['idx_business_month'] ?? null, $keys('wp_expense_claims')['idx_user_month'] ?? null, $keys('wp_expense_claims')['idx_approval_id'] ?? null],
  [['business_id', 'target_year_month'], ['user_id', 'target_year_month'], ['approval_id']]);
t('type_code は一意キー', $keys('wp_approval_types')['type_code'] ?? null, ['type_code']);
t('status の選択肢（§6.3）', $col('wp_approvals', 'status')['Type'], "enum('draft','pending','confirmed','rejected','dismissed','withdrawn','cancelled')");
t('status の既定は draft', $col('wp_approvals', 'status')['Default'], 'draft');
t('承認者の指定方法（§6.2）', $col('wp_approval_routes', 'approver_type')['Type'], "enum('specific_user','first_approver','final_approver')");
t('ログの操作（§6.5＋提出）', $col('wp_approval_logs', 'action')['Type'], "enum('submitted','step_approved','final_approved','rejected','dismissed','withdrawn','cancelled')");
t('meta_value は longtext・NULL可', [$col('wp_approval_meta', 'meta_value')['Type'], $col('wp_approval_meta', 'meta_value')['Null']], ['longtext', 'YES']);
t('申請者は bigint unsigned', $col('wp_approvals', 'user_id')['Type'], 'bigint(20) unsigned');
t('索引 idx_user_status', $keys('wp_approvals')['idx_user_status'] ?? null, ['user_id', 'status']);
t('索引 idx_type_step', $keys('wp_approval_routes')['idx_type_step'] ?? null, ['approval_type_id', 'step_order']);
t('索引 idx_approval_key', $keys('wp_approval_meta')['idx_approval_key'] ?? null, ['approval_id', 'meta_key']);

// 申請の既定値
$wpdb->insert('wp_approvals', ['user_id' => 5, 'approval_type_id' => 1]);
$row = $wpdb->get_row('SELECT * FROM wp_approvals WHERE user_id = 5');
t('新しい申請は下書き・ステップ1/1', [$row['status'], (int) $row['current_step'], (int) $row['total_steps'], $row['submitted_at']], ['draft', 1, 1, null]);
try { $bad = $db->query("INSERT INTO wp_approvals (user_id,approval_type_id,status) VALUES (5,1,'approved')"); $rej = !$bad || (int) $db->query("SELECT COUNT(*) FROM wp_approvals WHERE status=''")->fetch_row()[0] === 0; }
catch (mysqli_sql_exception $e) { $rej = true; }
t('定義に無い status は保存されない', $rej, true);
$db->query('DELETE FROM wp_approvals');

// 初期登録
Seeder::seed_types();
$types = $wpdb->get_results('SELECT type_code, type_name, is_active, sort_order FROM wp_approval_types ORDER BY sort_order');
t('初期6種別が入る', array_column($types, 'type_code'), ['paid_leave', 'late_early', 'expense', 'overtime', 'business_trip', 'trip_allowance']);
t('すべて有効', array_unique(array_column($types, 'is_active')), ['1']);
Seeder::seed_types();
t('2回目は増えない（べき等）', (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_approval_types'), 6);

// 人事の変更（名前の変更・無効化・独自種別の追加）を上書きしない。消えた種別は補う
$db->query("UPDATE wp_approval_types SET type_name='有給申請', is_active=0 WHERE type_code='paid_leave'");
$db->query("INSERT INTO wp_approval_types (type_code,type_name,sort_order) VALUES ('custom_x','独自の申請',7)");
$db->query("DELETE FROM wp_approval_types WHERE type_code='trip_allowance'");
Seeder::seed_types();
$pl = $wpdb->get_row("SELECT type_name, is_active FROM wp_approval_types WHERE type_code='paid_leave'");
t('名前の変更・無効化はそのまま', [$pl['type_name'], $pl['is_active']], ['有給申請', '0']);
t('独自の種別は残る', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_approval_types WHERE type_code='custom_x'"), 1);
t('無くなった初期種別は補う', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_approval_types WHERE type_code='trip_allowance'"), 1);
t('合計7種別', (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_approval_types'), 7);
$db->query('DELETE FROM wp_approval_types');

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
