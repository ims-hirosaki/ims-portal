<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static function can_manage_masters(): bool { return true; } public static function can_run_closing(): bool { return true; } public static function can_manage_users(): bool { return true; } public static function can_approve(): bool { return true; } }
  final class UserRepository {
    public static function get_commute_one_way_km(int $u): float { return 12.4; } public static function get_travel_unit_price(int $u): float { return 0.0; }
    public static function get_first_approver_id(int $u): ?int { return null; } public static function get_scheduled_work_hours(int $u): float { return 8.0; }
  }
}
namespace {
// 4t 往路・復路の事業分割（実DB）：分ける・やめる・事業の選択・同期（0円処理・削除）・提出チェック・ロック
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
class WP_Error { public $code; public $msg; function __construct($c,$m,$d=null){$this->code=$c;$this->msg=$m;} function get_error_code(){return $this->code;} function get_error_message(){return $this->msg;} }
function is_wp_error($x){ return $x instanceof \WP_Error; }
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
function current_time($f){ return '2026-10-05 10:00:00'; } function add_filter(...$a){} function do_action($h, ...$a){ $GLOBALS['fired'][] = [$h, ...$a]; }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Travel\CommuteEditService as E;
use IMS\Module\Travel\CommuteService as C;
use IMS\Module\Travel\ExpenseRepository as X;
use IMS\Module\Travel\SubmitCheck;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','monthly_summary','daily_attendance','attendance_logs','businesses','gasoline_price_history'] as $t) $wpdb->query("DELETE FROM wp_$t");
$mk=function($n,$s) use($wpdb){ $wpdb->insert('wp_businesses',['business_code'=>$n,'business_name'=>$n,'color_code'=>'#112233','is_active'=>1,'sort_order'=>$s,'is_default_for_paid_leave'=>$s===1?1:0]); return (int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses'); };
$b1=$mk('A',1); $b2=$mk('B',2);
$wpdb->insert('wp_gasoline_price_history',['unit_price'=>'27.00','apply_from'=>'2026-01','affected_count'=>0,'changed_by'=>1,'changed_at'=>'2026-01-01 00:00:00']);
$mkrow=function($uid,$date,$extra=[]) use($wpdb,$b1){ $wpdb->insert('wp_travel_expenses',$extra+['user_id'=>$uid,'work_date'=>$date,'expense_type'=>'commute','commute_type'=>'round_trip','business_id'=>$b1,'distance_km'=>24.8,'unit_price'=>27,'amount'=>648,'is_auto_generated'=>1]); return (int)$wpdb->get_var('SELECT MAX(id) FROM wp_travel_expenses'); };
$code=fn($r)=>is_wp_error($r)?$r->get_error_code():'ok';
$day=fn($uid,$d)=>X::commutes_for_date($uid,$d);
$punch=function($uid,$date) use($wpdb){ $wpdb->insert('wp_attendance_logs',['user_id'=>$uid,'work_date'=>$date,'punch_type'=>'clock_in','punched_at'=>"$date 09:00:00"]); };

// 分ける
$a=$mkrow(1,'2026-10-01');
t('往路・復路に分けられる', $code(E::split(1,$a)), 'ok');
$r=$day(1,'2026-10-01');
t('2件になる（往路→復路の順）', [count($r),$r[0]['commute_leg'],$r[1]['commute_leg']], [2,'outbound','inbound']);
t('どちらも片道・距離と単価は元のまま', [$r[0]['commute_type'],$r[1]['commute_type'],$r[0]['distance_km'],$r[1]['distance_km'],$r[1]['unit_price']], ['one_way','one_way','24.80','24.80','27.00']);
t('金額は往復距離の半分ずつ（12km×27=324円）', [$r[0]['amount'],$r[1]['amount']], ['324','324']);
t('事業は元の事業を両方に引き継ぐ', [$r[0]['business_id'],$r[1]['business_id']], [(string)$b1,(string)$b1]);
t('復路も自動生成の行として扱う', [$r[1]['is_auto_generated'],$r[1]['is_zero_suppressed'],$r[1]['expense_type']], ['1','0','commute']);
t('同じ日に3件目はできない（分けるのは1回だけ）', [$code(E::split(1,$a)),count($day(1,'2026-10-01'))], ['validation',2]);
t('復路から分けようとしても不可', $code(E::split(1,(int)$r[1]['id'])), 'validation');

// 往路・復路で別の事業を選ぶ
t('復路の事業だけ変える', $code(E::update(1,(int)$r[1]['id'],$b2,null)), 'ok');
$r=$day(1,'2026-10-01');
t('往路は元の事業・復路は別の事業・金額は変わらない', [$r[0]['business_id'],$r[1]['business_id'],$r[0]['amount'],$r[1]['amount']], [(string)$b1,(string)$b2,'324','324']);
t('分けている日は往復/片道を変えられない', [$code(E::update(1,(int)$r[0]['id'],null,'round_trip')),$day(1,'2026-10-01')[0]['commute_type']], ['validation','one_way']);

// 分けられない通勤
$one=$mkrow(1,'2026-10-02',['commute_type'=>'one_way','amount'=>324]);
t('片道の通勤は分けられない', $code(E::split(1,$one)), 'validation');
$zero=$mkrow(1,'2026-10-03',['amount'=>0,'is_zero_suppressed'=>1]);
t('0円処理（有給・振替休）の日は分けられない', $code(E::split(1,$zero)), 'validation');
$other=$mkrow(2,'2026-10-01');
t('他人の通勤は分けられない', [$code(E::split(1,$other)),count($day(2,'2026-10-01'))], ['not_found',1]);
$veh=$mkrow(1,'2026-10-04',['expense_type'=>'vehicle_rental','commute_type'=>null,'route_from'=>'a','route_to'=>'b']);
t('車両借り上げは分けられない', $code(E::split(1,$veh)), 'not_found');
t('存在しないID', $code(E::split(1,999999)), 'not_found');

// 提出前チェック：どちらかが未設定なら対象
$wpdb->query("UPDATE wp_travel_expenses SET business_id=NULL WHERE id=".(int)$r[0]['id']);
t('往路が未設定なら提出チェックの対象（1日）', SubmitCheck::unset_dates(X::commutes_in_range(1,'2026-10-01','2026-10-31')), ['2026-10-01']);
$wpdb->query("UPDATE wp_travel_expenses SET business_id=$b1 WHERE id=".(int)$r[0]['id']);
t('両方設定済みなら対象外', SubmitCheck::unset_dates(X::commutes_in_range(1,'2026-10-01','2026-10-02')), []);

// 集計：往路・復路の両方が事業別に入る
$live=\IMS\Module\Travel\StatementExpenses::live(1,'2026-10');
$names=array_column($live['commute']['rows'],'amount','name');
t('事業別集計（A=324+324(10/2片道)+0、B=324）', [$names['A'],$names['B']], [648,324]);

// 同期：有給になった日は両方0円、元に戻れば片道の金額で計算し直す
$punch(1,'2026-10-01');
$wpdb->insert('wp_daily_attendance',['user_id'=>1,'work_date'=>'2026-10-01','attendance_flag'=>'paid_leave','scheduled_minutes'=>480]);
t('分けた日が有給になると両方0円', [C::sync_day(1,'2026-10-01'),array_column($day(1,'2026-10-01'),'amount'),array_column($day(1,'2026-10-01'),'is_zero_suppressed')], ['updated',['0','0'],['1','1']]);
$wpdb->query("UPDATE wp_daily_attendance SET attendance_flag='none' WHERE user_id=1 AND work_date='2026-10-01'");
t('有給が戻ると両方、片道の金額（324円）に戻る', [C::sync_day(1,'2026-10-01'),array_column($day(1,'2026-10-01'),'amount'),array_column($day(1,'2026-10-01'),'commute_leg')], ['updated',['324','324'],['outbound','inbound']]);
t('もう一度呼んでも変わらない・件数も増えない', [C::sync_day(1,'2026-10-01'),count($day(1,'2026-10-01'))], ['unchanged',2]);
// 出勤打刻が無くなったら、往路・復路とも削除（4q）
$wpdb->query("UPDATE wp_attendance_logs SET voided_at='2026-10-01 12:00:00' WHERE user_id=1 AND work_date='2026-10-01'");
t('根拠が無くなると往路・復路とも削除される', [C::sync_day(1,'2026-10-01'),count($day(1,'2026-10-01'))], ['deleted',0]);

// 分けるのをやめる
$m=$mkrow(1,'2026-10-10'); E::split(1,$m);
$rm=$day(1,'2026-10-10');
$wpdb->query("UPDATE wp_travel_expenses SET business_id=$b2 WHERE id=".(int)$rm[1]['id']);
t('分けるのをやめられる（復路の行から指定しても可）', $code(E::merge(1,(int)$rm[1]['id'])), 'ok');
$r=$day(1,'2026-10-10');
t('1件の往復に戻る・事業は往路の事業・金額は往復分', [count($r),$r[0]['commute_type'],$r[0]['commute_leg'],$r[0]['business_id'],$r[0]['amount']], [1,'round_trip',null,(string)$b1,'648']);
t('分けていない日はやめられない', $code(E::merge(1,(int)$r[0]['id'])), 'validation');
t('やめた後はもう一度分けられる', $code(E::split(1,(int)$r[0]['id'])), 'ok');
t('他人の分割はやめられない', $code(E::merge(2,(int)$day(1,'2026-10-10')[0]['id'])), 'not_found');

// 提出済み以降はロック
$wpdb->insert('wp_monthly_summary',['user_id'=>1,'target_year_month'=>'2026-10','status'=>'submitted']);
$cnt=fn()=>count($day(1,'2026-10-10'));
t('提出済みは分けるのをやめられない', [$code(E::merge(1,(int)$day(1,'2026-10-10')[0]['id'])),$cnt()], ['month_locked',2]);
$n=$mkrow(1,'2026-10-20');
t('提出済みは分けられない', [$code(E::split(1,$n)),count($day(1,'2026-10-20'))], ['month_locked',1]);
$wpdb->query("UPDATE wp_monthly_summary SET status='confirmed' WHERE user_id=1");
t('確定後も不可', $code(E::split(1,$n)), 'month_locked');
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
