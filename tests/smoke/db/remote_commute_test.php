<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static function can_manage_masters(): bool { return true; } public static function can_run_closing(): bool { return true; } public static function can_manage_users(): bool { return true; } public static function can_approve(): bool { return true; } }
  final class UserRepository {
    public static $km = [1 => 12.4, 2 => 0.0]; public static $price = [1 => 0.0, 2 => 0.0];
    public static function get_commute_one_way_km(int $u): float { return self::$km[$u] ?? 0.0; }
    public static function get_travel_unit_price(int $u): float { return self::$price[$u] ?? 0.0; }
    public static function get_first_approver_id(int $u): ?int { return null; }
    public static function get_scheduled_work_hours(int $u): float { return 8.0; }
  }
}
namespace {
// 5ac-2 在宅の日の通勤交通費（実DB）
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
class WP_Error { public $code; function __construct($c,$m,$d=null){$this->code=$c;} function get_error_code(){return $this->code;} }
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
function current_time($f){ return '2026-10-05 10:00:00'; } function add_filter(...$a){} function is_wp_error($x){ return $x instanceof \WP_Error; }
// 本番の add_action と同じつなぎ方
function do_action($h, ...$a){ if ($h==='ims_attendance_remote_work_changed' || $h==='ims_attendance_flag_changed') \IMS\Module\Travel\CommuteService::on_day_changed($a[0],$a[1]); }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Travel\CommuteService as C;
use IMS\Module\Travel\GasolinePriceService;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','ims_travel_condition_history','gasoline_price_history','monthly_summary','daily_attendance','attendance_logs','businesses'] as $t) $wpdb->query("DELETE FROM wp_$t");
$wpdb->insert('wp_businesses',['business_code'=>'honsha','business_name'=>'本社業務','color_code'=>'#1E3A5F','is_active'=>1,'sort_order'=>1,'is_default_for_paid_leave'=>1]);
$PL=(int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses');

$punch=function($uid,$date,$type='clock_in') use($wpdb){ $wpdb->insert('wp_attendance_logs',['user_id'=>$uid,'work_date'=>$date,'punch_type'=>$type,'punched_at'=>"$date 09:00:00"]); };
$flag=function($uid,$date,$fl) use($wpdb){ $wpdb->insert('wp_daily_attendance',['user_id'=>$uid,'work_date'=>$date,'attendance_flag'=>$fl,'scheduled_minutes'=>480]); };
$row=fn($date)=>$wpdb->get_row("SELECT amount,is_zero_suppressed AS z,business_id AS b FROM wp_travel_expenses WHERE user_id=1 AND work_date='$date'",ARRAY_A);
use IMS\Module\Attendance\RemoteWorkService as W;
use IMS\Module\Attendance\DailyAttendanceRepository as D;
$wpdb->insert('wp_gasoline_price_history',['unit_price'=>'27.00','apply_from'=>'2026-01','affected_count'=>0,'changed_by'=>1,'changed_at'=>'2026-01-01 00:00:00']);
$code=fn($r)=>is_wp_error($r)?$r->get_error_code():$r;

$punch(1,'2026-10-01'); C::sync_day(1,'2026-10-01');
t('前提：出勤した日は往復分', $row('2026-10-01')['amount'], '648');
t('完全在宅を選ぶ', $code(W::set(1,'2026-10-01','full')), true);
t('完全在宅 → 0円（有給用の事業は入れない）', $row('2026-10-01'), ['amount'=>'0','z'=>'1','b'=>null]);
t('同じ区分をもう一度', $code(W::set(1,'2026-10-01','full')), true);
W::set(1,'2026-10-01','half');
t('半日在宅に変える → 往復分に戻る', $row('2026-10-01'), ['amount'=>'648','z'=>'0','b'=>null]);
W::set(1,'2026-10-01','full'); W::set(1,'2026-10-01','none');
t('在宅をやめる → 往復分に戻る', $row('2026-10-01')['amount'], '648');

// 打刻より先に在宅を選んだ日
W::set(1,'2026-10-02','full');
t('先に選んだだけでは通勤費を作らない', $row('2026-10-02'), null);
$punch(1,'2026-10-02'); C::on_punched(1,'clock_in','2026-10-02');
t('出勤を打刻しても0円', $row('2026-10-02')['amount'], '0');

// 片道にしていた日は、戻しても片道のまま
$punch(1,'2026-10-06'); C::sync_day(1,'2026-10-06');
$wpdb->query("UPDATE wp_travel_expenses SET commute_type='one_way', amount=324 WHERE work_date='2026-10-06'");
W::set(1,'2026-10-06','full'); t('片道の日も0円', $row('2026-10-06')['amount'], '0');
W::set(1,'2026-10-06','none'); t('戻すと片道の金額', $row('2026-10-06')['amount'], '324');

// 半日休＋残りを自宅で勤務
$flag(1,'2026-10-07','half_day_am'); $punch(1,'2026-10-07'); C::sync_day(1,'2026-10-07');
t('半日休で出社 → 往復分', $row('2026-10-07')['amount'], '648');
t('半日休の日に完全在宅は選べない', $code(W::set(1,'2026-10-07','full')), 'validation');
W::set(1,'2026-10-07','half'); t('半日休＋在宅（出社なし）→ 0円', $row('2026-10-07')['amount'], '0');
$flag(1,'2026-10-08','paid_leave'); t('有給の日は選べない', $code(W::set(1,'2026-10-08','full')), 'validation');

// 勤怠フラグ・労働時間は変えない
$wpdb->query("UPDATE wp_daily_attendance SET actual_minutes=240, note='メモ' WHERE work_date='2026-10-07'");
W::set(1,'2026-10-07','none'); $d=D::find(1,'2026-10-07');
t('在宅の保存でほかの列は変わらない', [$d['attendance_flag'],$d['actual_minutes'],$d['note'],$d['remote_work']], ['half_day_am','240','メモ','none']);
D::save(1,'2026-10-01',480,'none',null,['actual_minutes'=>480,'overtime_legal_min'=>0,'overtime_illegal_min'=>0,'late_night_minutes'=>0]);
W::set(1,'2026-10-01','full'); D::save(1,'2026-10-01',480,'none',null,['actual_minutes'=>420,'overtime_legal_min'=>0,'overtime_illegal_min'=>0,'late_night_minutes'=>0]);
t('打刻の再計算をしても在宅の区分は残る', D::find(1,'2026-10-01')['remote_work'], 'full');

t('存在しない日付', $code(W::set(1,'2026-02-31','full')), 'validation');
$wpdb->insert('wp_monthly_summary',['user_id'=>1,'target_year_month'=>'2026-10','status'=>'submitted']);
t('提出後は変えられない', [$code(W::set(1,'2026-10-01','none')),D::find(1,'2026-10-01')['remote_work'],$row('2026-10-01')['amount']], ['month_locked','full','0']);
echo $f ? "\n$f FAILED\n" : "\nALL PASS\n"; exit($f?1:0);
}
