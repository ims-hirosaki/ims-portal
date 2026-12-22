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
// 4d 通勤交通費の自動生成（実DB）：作成・べき等・勤怠フラグ連動・提出後ロック・編集を上書きしない
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
class WP_Error { public $code; function __construct($c,$m,$d=null){$this->code=$c;} function get_error_code(){return $this->code;} }
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
function current_time($f){ return '2026-10-05 10:00:00'; } function add_filter(...$a){} function do_action($h, ...$a){ $GLOBALS['fired'][] = [$h, ...$a]; }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Travel\CommuteService as C;
use IMS\Module\Travel\GasolinePriceService;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','ims_travel_condition_history','gasoline_price_history','monthly_summary','daily_attendance','attendance_logs','businesses'] as $t) $wpdb->query("DELETE FROM wp_$t");
$wpdb->insert('wp_businesses',['business_code'=>'honsha','business_name'=>'本社業務','color_code'=>'#1E3A5F','is_active'=>1,'sort_order'=>1,'is_default_for_paid_leave'=>1]);
$PL=(int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses');

$punch=function($uid,$date,$type='clock_in') use($wpdb){ $wpdb->insert('wp_attendance_logs',['user_id'=>$uid,'work_date'=>$date,'punch_type'=>$type,'punched_at'=>"$date 09:00:00"]); };
$flag=function($uid,$date,$fl) use($wpdb){ $wpdb->insert('wp_daily_attendance',['user_id'=>$uid,'work_date'=>$date,'attendance_flag'=>$fl,'scheduled_minutes'=>480]); };
$rows=fn($uid,$date)=>$wpdb->get_results("SELECT * FROM wp_travel_expenses WHERE user_id=$uid AND work_date='$date'",ARRAY_A);
$wpdb->insert('wp_gasoline_price_history',['unit_price'=>'27.00','apply_from'=>'2026-01','affected_count'=>0,'changed_by'=>1,'changed_at'=>'2026-01-01 00:00:00']);

// 出勤打刻 → 作成
$punch(1,'2026-10-01');
t('出勤打刻で作成', C::sync_day(1,'2026-10-01'), 'created');
$r=$rows(1,'2026-10-01'); 
t('作成内容', [count($r),$r[0]['distance_km'],$r[0]['unit_price'],$r[0]['amount'],$r[0]['business_id'],$r[0]['is_auto_generated'],$r[0]['commute_type']], [1,'24.80','27.00','648',null,'1','round_trip']);
t('べき等（2回目は変更なし・1件のまま）', [C::sync_day(1,'2026-10-01'),count($rows(1,'2026-10-01'))], ['unchanged',1]);

// 欠勤（打刻なし・フラグなし）→ 作らない
t('欠勤は作らない', [C::sync_day(1,'2026-10-02'),count($rows(1,'2026-10-02'))], ['unchanged',0]);
// 片道距離が未登録の社員は作らない
$punch(2,'2026-10-01'); t('距離未登録は作らない', [C::sync_day(2,'2026-10-01'),count($rows(2,'2026-10-01'))], ['unchanged',0]);

// 有給（打刻なし）→ 0円で作成
$flag(1,'2026-10-03','paid_leave');
t('有給は0円で作成', C::sync_day(1,'2026-10-03'), 'created');
$r=$rows(1,'2026-10-03'); t('有給の内容（有給用の既定の事業が入る）', [$r[0]['amount'],$r[0]['is_zero_suppressed'],$r[0]['business_id']], ['0','1',(string)$PL]);
// 半日休 → 全額
$punch(1,'2026-10-04'); $flag(1,'2026-10-04','half_day_am'); C::sync_day(1,'2026-10-04');
t('半日休は全額', $rows(1,'2026-10-04')[0]['amount'], '648');
// 既存の通常日が有給になった → 0円に
$flag(1,'2026-10-05','none'); $punch(1,'2026-10-05'); C::sync_day(1,'2026-10-05');
$wpdb->query("UPDATE wp_daily_attendance SET attendance_flag='paid_leave' WHERE user_id=1 AND work_date='2026-10-05'");
$GLOBALS['fired'] = [];
t('通常日が有給に → 更新', C::sync_day(1,'2026-10-05'), 'updated');
t('金額の入っていた通勤を0円にしたら知らせる（5o-3）', $GLOBALS['fired'], [['ims_travel_commute_zeroed', 1, '2026-10-05', 648]]);
t('0円になる＋事業が自動で入る', [$rows(1,'2026-10-05')[0]['amount'],$rows(1,'2026-10-05')[0]['is_zero_suppressed'],$rows(1,'2026-10-05')[0]['business_id']], ['0','1',(string)$PL]);
// 有給が戻った（打刻あり）→ 計算し直し
$wpdb->query("UPDATE wp_daily_attendance SET attendance_flag='none' WHERE user_id=1 AND work_date='2026-10-05'");
$GLOBALS['fired'] = [];
t('有給が戻ると更新', C::sync_day(1,'2026-10-05'), 'updated');
t('0円から戻すときは知らせない', $GLOBALS['fired'], []);
t('金額が戻る＋自動で入れた事業は未設定に戻る', [$rows(1,'2026-10-05')[0]['amount'],$rows(1,'2026-10-05')[0]['is_zero_suppressed'],$rows(1,'2026-10-05')[0]['business_id']], ['648','0',null]);
// 4p より前に作られた0円で事業未設定の行は、同期で既定の事業が入る
$wpdb->query("UPDATE wp_travel_expenses SET amount=0,is_zero_suppressed=1,business_id=NULL WHERE user_id=1 AND work_date='2026-10-03'");
t('0円で事業未設定の行に既定の事業が入る', [C::sync_day(1,'2026-10-03'),$rows(1,'2026-10-03')[0]['business_id']], ['updated',(string)$PL]);
// 既定の事業が停止中なら入れない
$wpdb->query("UPDATE wp_travel_expenses SET business_id=NULL WHERE user_id=1 AND work_date='2026-10-03'");
$wpdb->query("UPDATE wp_businesses SET is_active=0");
t('既定の事業が停止中なら未設定のまま', [C::sync_day(1,'2026-10-03'),$rows(1,'2026-10-03')[0]['business_id']], ['unchanged',null]);
$wpdb->query("UPDATE wp_businesses SET is_active=1");

// スタッフの編集（片道・事業）は上書きしない
$wpdb->query("UPDATE wp_travel_expenses SET commute_type='one_way', amount=324, business_id=1 WHERE user_id=1 AND work_date='2026-10-01'");
t('編集済みは触らない', [C::sync_day(1,'2026-10-01'),$rows(1,'2026-10-01')[0]['amount'],$rows(1,'2026-10-01')[0]['business_id']], ['unchanged','324','1']);

// 社員個別の単価を優先
\IMS\Support\UserRepository::$price[1]=30.0; $punch(1,'2026-10-06'); C::sync_day(1,'2026-10-06');
t('個別単価（24km×30）', [$rows(1,'2026-10-06')[0]['unit_price'],$rows(1,'2026-10-06')[0]['amount']], ['30.00','720']);
\IMS\Support\UserRepository::$price[1]=0.0;

// 提出済み以降は何もしない
$wpdb->insert('wp_monthly_summary',['user_id'=>1,'target_year_month'=>'2026-11','status'=>'submitted']);
$punch(1,'2026-11-02');
t('提出済みの月はロック', [C::sync_day(1,'2026-11-02'),count($rows(1,'2026-11-02'))], ['locked',0]);
$wpdb->query("UPDATE wp_monthly_summary SET status='rejected_by_admin' WHERE user_id=1 AND target_year_month='2026-11'");
t('差し戻し後は作成できる', C::sync_day(1,'2026-11-02'), 'created');

// フック入口：出勤以外の打刻では動かない・例外を外に出さない
$punch(1,'2026-10-07','clock_out'); C::on_punched(1,'clock_out','2026-10-07');
t('退勤打刻では作らない', count($rows(1,'2026-10-07')), 0);
$punch(1,'2026-10-07'); C::on_punched(1,'clock_in','2026-10-07');
t('出勤打刻のフックで作成', count($rows(1,'2026-10-07')), 1);
// 期間まとめて同期（運用開始前の打刻の補完）
foreach (['travel_expenses','daily_attendance','attendance_logs'] as $t) $wpdb->query("DELETE FROM wp_$t");
$punch(1,'2026-12-01'); $punch(1,'2026-12-03'); $punch(1,'2026-12-20'); $flag(1,'2026-12-02','paid_leave'); $flag(1,'2026-12-04','half_day_am');
$wpdb->insert('wp_attendance_logs',['user_id'=>1,'work_date'=>'2026-12-05','punch_type'=>'clock_in','punched_at'=>'2026-12-05 09:00:00','voided_at'=>'2026-12-05 10:00:00']);
t('候補日（打刻のある日＋0円フラグの日。範囲外・取り消し済み・半日休のみは除く）', \IMS\Module\Travel\ExpenseRepository::candidate_dates(1,'2026-12-01','2026-12-15'), ['2026-12-01','2026-12-02','2026-12-03']);
C::sync_period(1,'2026-12-01','2026-12-15');
$in=\IMS\Module\Travel\ExpenseRepository::commutes_in_range(1,'2026-12-01','2026-12-31');
$in=array_column($in,null,'work_date'); // 日付をキーにする
t('期間内の3日ぶんだけ作られる', array_keys($in), ['2026-12-01','2026-12-02','2026-12-03']);
t('有給は0円', [$in['2026-12-02']['amount'],$in['2026-12-02']['is_zero_suppressed']], ['0','1']);
C::sync_period(1,'2026-12-01','2026-12-15');
t('もう一度呼んでも増えない', count(\IMS\Module\Travel\ExpenseRepository::commutes_in_range(1,'2026-12-01','2026-12-31')), 3);
t('他の社員のぶんは見えない', \IMS\Module\Travel\ExpenseRepository::commutes_in_range(2,'2026-12-01','2026-12-31'), []);
// 根拠が無くなった日の通勤レコードの削除（4q）
foreach (['travel_expenses','daily_attendance','attendance_logs','monthly_summary'] as $t) $wpdb->query("DELETE FROM wp_$t");
$cnt=fn($uid,$type='commute')=>(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_travel_expenses WHERE user_id=$uid AND expense_type='$type'");
$punch(1,'2027-01-05'); C::sync_day(1,'2027-01-05');
t('削除の前提：行がある', $cnt(1), 1);
// 出勤打刻が取り消された（行は残っているが根拠が無い）
$wpdb->query("UPDATE wp_attendance_logs SET voided_at='2027-01-05 12:00:00' WHERE user_id=1 AND work_date='2027-01-05'");
t('出勤打刻が無くなった日の通勤レコードは削除される（事業を選んでいても）', [$wpdb->query("UPDATE wp_travel_expenses SET business_id=1 WHERE user_id=1") !== false, C::sync_day(1,'2027-01-05'), $cnt(1)], [true,'deleted',0]);
t('削除後にもう一度呼んでも何も起きない', C::sync_day(1,'2027-01-05'), 'unchanged');
// 別の出勤打刻が残っていれば消さない
$punch(1,'2027-01-06'); $punch(1,'2027-01-06'); C::sync_day(1,'2027-01-06');
$wpdb->query("UPDATE wp_attendance_logs SET voided_at='2027-01-06 12:00:00' WHERE user_id=1 AND work_date='2027-01-06' AND log_id=(SELECT m FROM (SELECT MIN(log_id) m FROM wp_attendance_logs WHERE user_id=1 AND work_date='2027-01-06') x)");
t('出勤打刻が1件でも残っていれば消さない', [C::sync_day(1,'2027-01-06'),$cnt(1)], ['unchanged',1]);
// 有給の取り消し（打刻なし）
$flag(1,'2027-01-07','paid_leave'); C::sync_day(1,'2027-01-07');
t('有給の0円レコードができる', $cnt(1), 2);
$wpdb->query("UPDATE wp_daily_attendance SET attendance_flag='none' WHERE user_id=1 AND work_date='2027-01-07'");
t('有給が取り消され打刻も無い日は削除される', [C::sync_day(1,'2027-01-07'),$cnt(1)], ['deleted',1]);
// 車両借り上げ・他の社員の行は消さない
$wpdb->insert('wp_travel_expenses',['user_id'=>1,'work_date'=>'2027-01-05','expense_type'=>'vehicle_rental','business_id'=>1,'distance_km'=>8.5,'unit_price'=>21,'amount'=>357,'is_round_trip'=>1,'route_from'=>'a','route_to'=>'b']);
$wpdb->insert('wp_travel_expenses',['user_id'=>2,'work_date'=>'2027-01-05','expense_type'=>'commute','commute_type'=>'round_trip','business_id'=>1,'distance_km'=>24.8,'unit_price'=>27,'amount'=>648]);
C::sync_day(1,'2027-01-05');
t('同じ日の車両借り上げは消さない', $cnt(1,'vehicle_rental'), 1);
t('他の社員の通勤レコードは消さない', $cnt(2), 1);
// 提出済みの月度は消さない
$wpdb->insert('wp_travel_expenses',['user_id'=>1,'work_date'=>'2027-02-03','expense_type'=>'commute','commute_type'=>'round_trip','business_id'=>1,'distance_km'=>24.8,'unit_price'=>27,'amount'=>648]);
$wpdb->insert('wp_monthly_summary',['user_id'=>1,'target_year_month'=>'2027-02','status'=>'submitted']);
t('提出済みの月度は根拠が無くても消さない', [C::sync_day(1,'2027-02-03'),$cnt(1)], ['locked',2]);
$wpdb->query("UPDATE wp_monthly_summary SET status='confirmed' WHERE user_id=1 AND target_year_month='2027-02'");
t('確定後も消さない', [C::sync_day(1,'2027-02-03'),$cnt(1)], ['locked',2]);
$wpdb->query("UPDATE wp_monthly_summary SET status='rejected_by_admin' WHERE user_id=1 AND target_year_month='2027-02'");
t('差し戻し後は片付けられる', [C::sync_day(1,'2027-02-03'),$cnt(1)], ['deleted',1]);
// 期間まとめて同期：既に行がある日も見て片付ける
$wpdb->insert('wp_travel_expenses',['user_id'=>1,'work_date'=>'2027-03-10','expense_type'=>'commute','commute_type'=>'round_trip','business_id'=>1,'distance_km'=>24.8,'unit_price'=>27,'amount'=>648]);
t('期間の同期対象に、行がある日も入る', in_array('2027-03-10', \IMS\Module\Travel\ExpenseRepository::candidate_dates(1,'2027-03-01','2027-03-31'), true), true);
C::sync_period(1,'2027-03-01','2027-03-31');
t('期間の同期で根拠の無い行が片付く', count(\IMS\Module\Travel\ExpenseRepository::commutes_in_range(1,'2027-03-01','2027-03-31')), 0);
// 打刻の取り消しのフック入口
$punch(1,'2027-04-02'); C::on_day_changed(1,'2027-04-02');
$wpdb->query("UPDATE wp_attendance_logs SET voided_at='2027-04-02 12:00:00' WHERE user_id=1 AND work_date='2027-04-02'");
C::on_day_changed(1,'2027-04-02');
t('打刻の取り消しのフックで通勤レコードが消える', \IMS\Module\Travel\ExpenseRepository::commutes_in_range(1,'2027-04-01','2027-04-30'), []);

// 4aa 単価はその日の月度に効いている単価（2027-06月度から31円を予約）
$wpdb->insert('wp_gasoline_price_history',['unit_price'=>'31.00','apply_from'=>'2027-06','affected_count'=>0,'changed_by'=>1,'changed_at'=>'2026-10-01 00:00:00']);
$punch(1,'2027-05-10'); $punch(1,'2027-06-10');
C::sync_day(1,'2027-06-10'); C::sync_day(1,'2027-05-10'); // 予約の後から、前の月の分を作り足しても
t('予約より前の月度は前の単価（24km×27）', [$rows(1,'2027-05-10')[0]['unit_price'],$rows(1,'2027-05-10')[0]['amount']], ['27.00','648']);
t('予約の月度からは予約の単価（24km×31）', [$rows(1,'2027-06-10')[0]['unit_price'],$rows(1,'2027-06-10')[0]['amount']], ['31.00','744']);
// 5ab-2 同じ社員・同じ日の処理は1つずつ（A25）。別の接続が排他を持っている間は作らない
$other=new \MiniWpdb; $L=\IMS\Module\Travel\CommuteDayLock::name(1,'2026-12-01');
$punch(1,'2026-12-01'); $punch(1,'2026-12-02');
$other->get_var("SELECT GET_LOCK('$L',0)");
t('ほかの処理の間は作らない', [C::sync_day(1,'2026-12-01'),count($rows(1,'2026-12-01'))], ['failed',0]);
t('別の日は待たずに作れる', C::sync_day(1,'2026-12-02'), 'created');
$id2=(int)$rows(1,'2026-12-02')[0]['id']; $L2=\IMS\Module\Travel\CommuteDayLock::name(1,'2026-12-02');
$other->get_var("SELECT GET_LOCK('$L2',0)");
t('ほかの処理の間は分割もしない', [\IMS\Module\Travel\CommuteEditService::split(1,$id2)->get_error_code(),count($rows(1,'2026-12-02'))], ['busy',1]);
$other->get_var("SELECT RELEASE_LOCK('$L')"); $other->get_var("SELECT RELEASE_LOCK('$L2')");
t('終われば作れる・分けられる', [C::sync_day(1,'2026-12-01'),\IMS\Module\Travel\CommuteEditService::split(1,$id2),count($rows(1,'2026-12-02'))], ['created',true,2]);
t('終わったら排他を手放す', [$other->get_var("SELECT IS_FREE_LOCK('$L')"),$other->get_var("SELECT IS_FREE_LOCK('$L2')")], ['1','1']);
t('ロック名は64文字以内', strlen(\IMS\Module\Travel\CommuteDayLock::name(PHP_INT_MAX,'2026-12-01'))<=64, true);
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
