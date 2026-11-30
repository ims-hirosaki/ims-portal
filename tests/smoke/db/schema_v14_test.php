<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
// 4r DB_VERSION 14：列の追加（wp_monthly_summary.snapshot_travel・wp_travel_expenses.commute_leg）が実DBで通り、既存の行を壊さない
define('ABSPATH','/');
class SchemaWpdb { public $prefix='wp_'; function get_charset_collate(){ return 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'; } }
$wpdb = new SchemaWpdb;
foreach (['Attendance','Travel'] as $m) require IMS_SMOKE_ROOT . "/src/Module/$m/Schema.php";
$db = new mysqli(getenv('IMS_TEST_DB_HOST') ?: 'localhost', getenv('IMS_TEST_DB_USER') ?: 'wp', getenv('IMS_TEST_DB_PASS') ?: 'wp', getenv('IMS_TEST_DB_NAME') ?: 't');
$db->set_charset('utf8mb4');
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
$ddls = array_merge(IMS\Module\Attendance\Schema::contribute([]), IMS\Module\Travel\Schema::contribute([]));
$by = []; foreach ($ddls as $d) { if (preg_match('/CREATE TABLE (\S+)/', $d, $m)) { $by[$m[1]] = $d; } }
$cols = fn($table)=>array_column($db->query("SHOW COLUMNS FROM $table")->fetch_all(MYSQLI_ASSOC), 'Field');

// 新規作成（setup.php が作ったもの）
t('wp_monthly_summary に snapshot_travel がある', in_array('snapshot_travel', $cols('wp_monthly_summary'), true), true);
t('wp_travel_expenses に commute_leg がある', in_array('commute_leg', $cols('wp_travel_expenses'), true), true);
$leg = $db->query("SHOW COLUMNS FROM wp_travel_expenses LIKE 'commute_leg'")->fetch_assoc();
t('commute_leg は enum(outbound,inbound)・既定NULL', [$leg['Type'], $leg['Null'], $leg['Default']], ["enum('outbound','inbound')", 'YES', null]);
$snap = $db->query("SHOW COLUMNS FROM wp_monthly_summary LIKE 'snapshot_travel'")->fetch_assoc();
t('snapshot_travel は json（longtext）・既定NULL', [in_array($snap['Type'], ['json','longtext'], true), $snap['Null'], $snap['Default']], [true, 'YES', null]);

// 旧バージョン（v13）のテーブルに、dbDeltaが出す ALTER TABLE ... ADD COLUMN と同じ変更を当てる
foreach (['wp_monthly_summary' => 'snapshot_travel', 'wp_travel_expenses' => 'commute_leg'] as $table => $col) {
    $db->query("DROP TABLE IF EXISTS {$table}_old");
    $db->query("CREATE TABLE {$table}_old LIKE $table");
    $db->query("ALTER TABLE {$table}_old DROP COLUMN $col");
    t("旧テーブルから $col が無い状態を作れる", in_array($col, $cols("{$table}_old"), true), false);
    if ($table === 'wp_travel_expenses') {
        $db->query("INSERT INTO {$table}_old (user_id,work_date,expense_type,unit_price,amount) VALUES (1,'2026-10-01','commute',27,648)");
    } else {
        $db->query("INSERT INTO {$table}_old (user_id,target_year_month,status) VALUES (1,'2026-10','confirmed')");
    }
    preg_match('/^\s*(' . $col . ' [^\n]+?),?\s*$/m', $by[$table], $m);
    $ok = $db->query("ALTER TABLE {$table}_old ADD COLUMN {$m[1]}");
    t("旧テーブルに $col を追加できる", $ok, true);
    t("追加後、既存の行が残り $col は NULL", [(int)$db->query("SELECT COUNT(*) FROM {$table}_old")->fetch_row()[0], $db->query("SELECT $col FROM {$table}_old")->fetch_row()[0]], [1, null]);
    $db->query("DROP TABLE {$table}_old");
}

// 値を入れて読める
$db->query("DELETE FROM wp_travel_expenses");
$db->query("INSERT INTO wp_travel_expenses (user_id,work_date,expense_type,commute_type,commute_leg,unit_price,amount) VALUES (1,'2026-10-01','commute','one_way','outbound',27,324),(1,'2026-10-01','commute','one_way','inbound',27,324)");
t('往路・復路の2件を保存できる', $db->query("SELECT GROUP_CONCAT(commute_leg ORDER BY commute_leg) FROM wp_travel_expenses")->fetch_row()[0], 'outbound,inbound');
try {
    $db->query("INSERT INTO wp_travel_expenses (user_id,work_date,expense_type,commute_leg,unit_price,amount) VALUES (1,'2026-10-02','commute','xx',27,1)");
    $rejected = (int)$db->query("SELECT COUNT(*) FROM wp_travel_expenses WHERE work_date='2026-10-02' AND commute_leg='xx'")->fetch_row()[0] === 0;
} catch (mysqli_sql_exception $e) {
    $rejected = true; // strictモードでは不正な値はエラーで拒否される
}
t('往路・復路以外の値は保存されない', $rejected, true);
$db->query("DELETE FROM wp_travel_expenses");
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
