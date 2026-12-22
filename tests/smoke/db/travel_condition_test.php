<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static function can_manage_masters(): bool { return true; } public static function can_run_closing(): bool { return true; } public static function can_manage_users(): bool { return true; } public static function can_approve(): bool { return true; } }
  final class UserRepository {
    public static function get_commute_one_way_km(int $u): float { return (float) ($GLOBALS['META'][$u]['commute_one_way_km'] ?? 0); }
    public static function get_travel_unit_price(int $u): float { return (float) ($GLOBALS['META'][$u]['travel_unit_price'] ?? 0); }
    public static function get_first_approver_id(int $u): ?int { return null; } public static function get_scheduled_work_hours(int $u): float { return 8.0; }
  }
}
namespace {
// 5ab-12 社員の単価・通勤距離の変更（実DB）：使い始める日以降の、提出前の月の明細だけを計算し直す（A12）
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
require __DIR__ . '/miniwpdb.php'; $wpdb = new \MiniWpdb;
class WP_Error { public $c; function __construct($c, $m, $d = null) { $this->c = $c; } function get_error_code() { return $this->c; } }
$META = []; function update_user_meta($u, $k, $v) { $GLOBALS['META'][$u][$k] = $v; }
$OPT = []; function get_option($k, $d = false) { return $GLOBALS['OPT'][$k] ?? $d; }
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-23' : '2026-12-23 10:00:00'; }
$HOOKS = []; function add_action($h, $cb, $p = 10, $n = 1) { $GLOBALS['HOOKS'][$h] = $cb; } function do_action($h, ...$a) { if (isset($GLOBALS['HOOKS'][$h])) ($GLOBALS['HOOKS'][$h])(...$a); }
spl_autoload_register(function ($c) { if (str_starts_with($c, 'IMS\\')) { $p = IMS_SMOKE_ROOT . '/src/' . str_replace('\\', '/', substr($c, 4)) . '.php'; if (is_readable($p)) require $p; } });
use IMS\Module\User\TravelConditionRepository as T;
use IMS\Module\Travel\CommuteService as C;
use IMS\Module\Travel\GasolinePriceService as G;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
foreach (['travel_expenses', 'gasoline_price_history', 'monthly_summary', 'daily_attendance', 'attendance_logs', 'ims_travel_condition_history'] as $tb) $wpdb->query("DELETE FROM wp_$tb");
add_action(T::HOOK, ['IMS\Module\Travel\TravelConditionService', 'on_changed'], 10, 2);
$punch = function ($u, $d) use ($wpdb) { $wpdb->insert('wp_attendance_logs', ['user_id' => $u, 'work_date' => $d, 'punch_type' => 'clock_in', 'punched_at' => "$d 09:00:00"]); C::sync_day($u, $d); };
$amt = fn($u, $d) => array_map('intval', $wpdb->get_col("SELECT amount FROM wp_travel_expenses WHERE user_id=$u AND work_date='$d' ORDER BY id"));

// 1：単価27円・片道12.4km（往復24km＝648円）の社員が、12/10 に引っ越した
$META[1] = ['travel_unit_price' => '27.00', 'commute_one_way_km' => '12.40'];
foreach (['2026-11-20', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-14', '2026-12-15'] as $d) $punch(1, $d);
$wpdb->query("UPDATE wp_travel_expenses SET commute_type='one_way', amount=324, business_id=7 WHERE user_id=1 AND work_date='2026-12-11'");
$wpdb->query("UPDATE wp_travel_expenses SET is_zero_suppressed=1, amount=0 WHERE user_id=1 AND work_date='2026-12-14'");
$wpdb->insert('wp_travel_expenses', ['user_id' => 1, 'work_date' => '2026-12-15', 'expense_type' => 'vehicle_rental', 'is_round_trip' => 1, 'distance_km' => '8.50', 'unit_price' => '27.00', 'amount' => 459, 'business_id' => 7]);
t('変更前', [$amt(1, '2026-12-09'), $amt(1, '2026-12-10')], [[648], [648]]);
T::save(1, 27.0, 5.0, '2026-12-10', 99);
t('使い始める日より前は変わらない', [$amt(1, '2026-11-20'), $amt(1, '2026-12-09')], [[648], [648]]);
t('使い始める日から変わる', $amt(1, '2026-12-10'), [270]);
t('片道・事業はそのまま、金額だけ変わる', $wpdb->get_row("SELECT commute_type, business_id, amount FROM wp_travel_expenses WHERE user_id=1 AND work_date='2026-12-11'"), ['commute_type' => 'one_way', 'business_id' => '7', 'amount' => '135']);
t('有給の日は0円のまま、距離は直る', $wpdb->get_row("SELECT amount, distance_km FROM wp_travel_expenses WHERE user_id=1 AND work_date='2026-12-14'"), ['amount' => '0', 'distance_km' => '10.00']);
t('距離の変更で、車両借り上げは変わらない', $amt(1, '2026-12-15'), [270, 459]);
$punch(1, '2026-12-08'); $punch(1, '2026-12-16');
t('あとから作った通勤費も、その日の距離で計算する', [$amt(1, '2026-12-08'), $amt(1, '2026-12-16')], [[648], [270]]);
T::save(1, 30.0, 5.0, '2026-12-15', 99);
t('単価の変更は、通勤と車両借り上げの両方に効く', [$amt(1, '2026-12-10'), $amt(1, '2026-12-15')], [[270], [300, 510]]);
t('履歴：これまでの値・距離・単価の3行', array_map(fn($r) => [$r['unit_price'], $r['one_way_km'], $r['apply_from']], T::rows(1)), [['30.00', '5.00', '2026-12-15'], ['27.00', '5.00', '2026-12-10'], ['27.00', '12.40', '2000-01-01']]);
T::save(1, 30.0, 5.0, '', 99);
t('値を変えずに保存しても履歴は増えない', count(T::rows(1)), 3);
T::save(1, 30.0, null, '', 99); T::save(1, null, 6.0, '2027-01-10', 99);
t('先の日からの変更は、今ある明細を変えない', [$amt(1, '2026-12-16'), T::for_date(1, '2027-01-09')['one_way_km'], T::for_date(1, '2027-01-10')['one_way_km']], [[300], 5.0, 6.0]);

// 2：提出済みの月は変えない
$META[2] = ['travel_unit_price' => '27.00', 'commute_one_way_km' => '12.40'];
$punch(2, '2026-11-20'); $punch(2, '2026-12-10');
$wpdb->insert('wp_monthly_summary', ['user_id' => 2, 'target_year_month' => '2026-11', 'status' => 'submitted']);
T::save(2, 27.0, 5.0, '2026-11-01', 99);
t('提出済みの11月は変わらず、12月は変わる', [$amt(2, '2026-11-20'), $amt(2, '2026-12-10')], [[648], [270]]);

// 3：単価が無く0円だった日は、今日からの登録でも直る。距離はその日のまま
$META[3] = ['travel_unit_price' => '0.00', 'commute_one_way_km' => '12.40'];
$punch(3, '2026-12-01');
t('単価が無いので0円', $amt(3, '2026-12-01'), [0]);
T::save(3, 27.0, 5.0, '', 99);
t('0円だった日に単価が入る（距離は変更前のまま）', $amt(3, '2026-12-01'), [648]);

// 4：初めて距離を登録（日付は空欄）→ それまでの出勤日にも作られる
$punch(4, '2026-12-02');
t('距離が未登録なら作られない', $amt(4, '2026-12-02'), []);
T::save(4, 27.0, 5.0, '', 99); C::sync_period(4, '2026-12-01', '2026-12-31');
t('登録後は、それまでの日にも作られる', $amt(4, '2026-12-02'), [270]);

// 5：途中から個別単価になった社員。共通単価の変更は、個別単価より前の日にだけ効く
$wpdb->insert('wp_gasoline_price_history', ['unit_price' => '20.00', 'apply_from' => '2026-01', 'affected_count' => 0, 'changed_by' => 1, 'changed_at' => '2026-01-01 00:00:00']);
$META[5] = ['travel_unit_price' => '0.00', 'commute_one_way_km' => '5.00'];
$punch(5, '2026-12-01'); $punch(5, '2026-12-20');
T::save(5, 30.0, null, '2026-12-10', 99);
t('個別単価は使い始める日から', [$amt(5, '2026-12-01'), $amt(5, '2026-12-20')], [[200], [300]]);
G::apply(1, '25', '2026-12');
t('共通単価の変更は、個別単価より前の日にだけ効く', [$amt(5, '2026-12-01'), $amt(5, '2026-12-20')], [[250], [300]]);
$wpdb->query('DELETE FROM wp_ims_travel_condition_history');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
