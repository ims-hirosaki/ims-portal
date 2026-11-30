<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static function can_manage_masters(): bool { return true; } public static function can_run_closing(): bool { return true; } public static function can_manage_users(): bool { return true; } public static function can_approve(): bool { return true; } }
  final class UserRepository {
    public static function get_commute_one_way_km(int $u): float { return 12.4; } public static function get_travel_unit_price(int $u): float { return 27.0; }
    public static function get_first_approver_id(int $u): ?int { return null; } public static function get_scheduled_work_hours(int $u): float { return 8.0; }
  }
}
namespace IMS\Module\Attendance {
  final class AttendanceGridService { public static function month_data(int $u, string $ym): array { return ['days' => []]; } }
}
namespace {
// 4j 管理者の確認画面の交通費・車両借り上げ（読み取り専用）：何も書き込まない・編集部品が出ない
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
function current_time($f){ return '2026-10-05 10:00:00'; } function add_filter(...$a){}
function esc_html($s){ return htmlspecialchars((string)$s,ENT_QUOTES); } function esc_attr($s){ return esc_html($s); } function esc_url($s){ return esc_html($s); }
function add_query_arg($a,$u=''){ return $u.(str_contains($u,'?')?'&':'?').http_build_query($a); } function home_url($p){ return 'https://x'.$p; }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Travel\TravelTabView as T;
use IMS\Module\Travel\VehicleTabView as V;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','monthly_summary','businesses','attendance_logs','daily_attendance','project_hours'] as $t) $wpdb->query("DELETE FROM wp_$t");
$wpdb->insert('wp_businesses',['business_code'=>'a','business_name'=>'本社業務','color_code'=>'#1E3A5F','is_active'=>1,'sort_order'=>1]);
$b1=(int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses');
$wpdb->insert('wp_businesses',['business_code'=>'b','business_name'=>'氷河期事業','color_code'=>'#2E7D32','is_active'=>1,'sort_order'=>2]);
$b2=(int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses');
// 打刻はあるが、通勤費はまだ作られていない状態（管理者が開いても作ってはいけない）
$wpdb->insert('wp_attendance_logs',['user_id'=>1,'work_date'=>'2026-10-01','punch_type'=>'clock_in','punched_at'=>'2026-10-01 09:00:00']);
$wpdb->insert('wp_project_hours',['user_id'=>1,'work_date'=>'2026-10-01','business_id'=>$b1,'start_time'=>'09:00:00','end_time'=>'17:00:00','minutes'=>480]);
$n=fn()=>(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_travel_expenses');

ob_start(); T::render(1,'2026-10','2026-10-01','2026-10-05',true); $h=ob_get_clean();
t('管理者の閲覧は通勤費を作らない', $n(), 0);
t('編集中の月でもプルダウンが出ない', str_contains($h,'<select'), false);
$wpdb->insert('wp_travel_expenses',['user_id'=>1,'work_date'=>'2026-10-01','expense_type'=>'commute','commute_type'=>'round_trip','business_id'=>null,'distance_km'=>24.8,'unit_price'=>27,'amount'=>648,'is_auto_generated'=>1]);
ob_start(); T::render(1,'2026-10','2026-10-01','2026-10-05',true); $h=ob_get_clean();
t('事業の自動設定もしない（未設定のまま・警告が出る）', [$wpdb->get_var('SELECT business_id FROM wp_travel_expenses'),str_contains($h,'⚠ 未設定'),str_contains($h,'648円')], [null,true,true]);
ob_start(); T::render(1,'2026-10','2026-10-01','2026-10-05'); $h2=ob_get_clean();
t('（参考）スタッフ画面なら自動設定される', [$wpdb->get_var('SELECT business_id FROM wp_travel_expenses'),str_contains($h2,'<select')], [(string)$b1,true]);

$wpdb->insert('wp_travel_expenses',['user_id'=>1,'work_date'=>'2026-10-02','expense_type'=>'vehicle_rental','route_from'=>'自宅','route_to'=>'取引先','is_round_trip'=>1,'business_id'=>$b2,'distance_km'=>8.5,'unit_price'=>21,'amount'=>357]);
$wpdb->insert('wp_travel_expenses',['user_id'=>1,'work_date'=>'2026-10-03','expense_type'=>'vehicle_rental','route_from'=>'本社','route_to'=>'現場','is_round_trip'=>0,'business_id'=>$b1,'distance_km'=>10,'unit_price'=>21,'amount'=>210]);
$url=fn(int $b)=>'https://admin/page?user_id=1'.($b>0?"&biz=$b":'');
ob_start(); V::render(1,'2026-10','2026-10-01','2026-10-31',true,$url); $h=ob_get_clean();
t('車両借り上げ：追加フォーム・削除ボタンが出ない', [str_contains($h,'tv-vehicle-form'),str_contains($h,'class="tv-delete"')], [false,false]);
t('車両借り上げ：明細と小計は見える', [str_contains($h,'357円'),str_contains($h,'210円'),str_contains($h,'氷河期事業 の小計（1件）')], [true,true,true]);
t('車両借り上げ：チップのURLは管理画面', [str_contains($h,'href="https://admin/page?user_id=1"'),str_contains($h,"href=\"https://admin/page?user_id=1&amp;biz=$b2\"")], [true,true]);
ob_start(); V::render(1,'2026-10','2026-10-01','2026-10-31'); $h=ob_get_clean();
t('（参考）スタッフ画面ならフォームが出る・URLはポータル', [str_contains($h,'tv-vehicle-form'),str_contains($h,'https://x/portal/attendance/')], [true,true]);
t('閲覧しても行は増減しない', (int)$wpdb->get_var("SELECT COUNT(*) FROM wp_travel_expenses WHERE expense_type='vehicle_rental'"), 2);
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
