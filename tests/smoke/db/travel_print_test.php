<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static function can_run_closing(): bool { return true; } public static function can_manage_users(): bool { return true; } public static function can_approve(): bool { return true; } }
}
namespace IMS\Module\User {
  final class EmployeeRepository { public static function list_employees(bool $i=false): array { return array_map(fn($id)=>new \WP_User($id), [2,1,3]); } }
}
namespace {
// 4l 印刷用の交通費・車両借り上げ明細（実DB）：確定済みだけ・1人1ページ・事業の色・集計・エスケープ
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A'); define('IMS_PORTAL_URL','https://x/'); define('IMS_PORTAL_VERSION','t');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
class WP_User { public $ID; public $display_name; function __construct($id){ $this->ID=$id; $this->display_name=[1=>'佐藤',2=>'<i>鈴木</i>',3=>'高橋'][$id]; } }
function get_user_meta($id,$k,$s){ return [1=>'E001',2=>'E002',3=>'E003'][$id]; } function get_userdata($id){ return new \WP_User($id); }
function esc_html($s){ return htmlspecialchars((string)$s,ENT_QUOTES); } function esc_attr($s){ return esc_html($s); } function esc_url($s){ return esc_html($s); }
function esc_html__($s,$d=''){ return $s; } function current_time($f){ return date($f,strtotime('2026-11-05 10:00:00')); }
function add_query_arg($a,$u=''){ return $u.'?'.http_build_query($a); } function admin_url($p){ return 'https://x/wp-admin/'.$p; } function wp_nonce_url($u,$a){ return $u.'&n=1'; } function add_filter(...$a){}
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Travel\TravelPrintPage as P;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','monthly_summary','businesses'] as $t) $wpdb->query("DELETE FROM wp_$t");
$mk=function($n,$c,$s) use($wpdb){ $wpdb->insert('wp_businesses',['business_code'=>$n,'business_name'=>$n,'color_code'=>$c,'is_active'=>1,'sort_order'=>$s]); return (int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses'); };
$b1=$mk('本社業務','#1E3A5F',1); $b2=$mk('氷河期事業','#2E7D32',2);
$st=function($uid,$s) use($wpdb){ $wpdb->insert('wp_monthly_summary',['user_id'=>$uid,'target_year_month'=>'2026-10','status'=>$s,'final_approved_by'=>$s==='confirmed'?3:null,'final_approved_at'=>$s==='confirmed'?'2026-11-02 10:00:00':null]); };
$st(1,'confirmed'); $st(2,'confirmed'); $st(3,'checked');
$ins=function($uid,$date,$type,$bid,$amt,$extra=[]) use($wpdb){ $wpdb->insert('wp_travel_expenses',$extra+['user_id'=>$uid,'work_date'=>$date,'expense_type'=>$type,'commute_type'=>$type==='commute'?'round_trip':null,'business_id'=>$bid,'distance_km'=>24.8,'unit_price'=>27,'amount'=>$amt]); };
$ins(1,'2026-10-01','commute',$b1,648); $ins(1,'2026-10-02','commute',$b2,648); $ins(1,'2026-10-05','commute',$b1,0,['is_zero_suppressed'=>1]);
$ins(1,'2026-10-02','vehicle_rental',$b2,357,['route_from'=>'自宅','route_to'=>'<b>取引先</b>','is_round_trip'=>1,'distance_km'=>8.5]);
$ins(1,'2026-10-03','vehicle_rental',$b1,210,['route_from'=>'本社','route_to'=>'現場','is_round_trip'=>0,'distance_km'=>10]);
$ins(1,'2026-09-30','commute',$b1,999);   // 期間外
$ins(2,'2026-10-01','commute',null,648);  // 事業未設定
$ins(3,'2026-10-01','commute',$b1,555);   // 未確定

$doc=function(array $targets,bool $batch) { $m=new \ReflectionMethod(P::class,'render_document'); $m->setAccessible(true); ob_start(); $m->invoke(null,'2026-10',$targets,$batch); return ob_get_clean(); };
t('確定判定', [P::is_confirmed(1,'2026-10'),P::is_confirmed(3,'2026-10'),P::is_confirmed(9,'2026-10')], [true,false,false]);
$h=$doc([new \WP_User(1),new \WP_User(2)],true);
t('1人1ページ（シートが2つ）', substr_count($h,'<section class="tp-sheet">'), 2);
t('見出し：氏名・社員番号・期間', [str_contains($h,'E001'),str_contains($h,'佐藤'),str_contains($h,'10月1日 〜 10月31日')], [true,true,true]);
t('通勤：記録のある日だけ（期間外は入らない）', [str_contains($h,'10/1（木）'),str_contains($h,'10/2（金）'),str_contains($h,'9/30')], [true,true,false]);
t('通勤：0円処理の表示', str_contains($h,'※0円処理'), true);
t('通勤：事業の色（行の左端・点）', [str_contains($h,'box-shadow: inset 4px 0 0 #1E3A5F'),str_contains($h,'background:#2E7D32')], [true,true]);
t('通勤：事業未設定は（未設定）', str_contains($h,'（未設定）'), true);
t('車両借り上げ：事業ごとの表と小計', [str_contains($h,'小計（1件）'),str_contains($h,'357円'),str_contains($h,'210円')], [true,true,true]);
t('往復の距離（8.5km×2＝17）', str_contains($h,'<td class="tp-num">17</td>'), true);
t('事業別のまとめ：本社業務858円・氷河期1,005円・総合計1,863円', str_contains($h,'858円') && str_contains($h,'1,005円') && str_contains($h,'1,863円'), true);
t('合計', [str_contains($h,'交通費の合計'),str_contains($h,'648円')], [true,true]);
t('最終承認の記録', str_contains($h,'高橋　2026年11月2日 10:02') || str_contains($h,'高橋　2026年11月2日 10:00'), true);
t('エスケープ（氏名・目的地）', [str_contains($h,'<i>鈴木</i>'),str_contains($h,'&lt;i&gt;鈴木&lt;/i&gt;'),str_contains($h,'<b>取引先</b>'),str_contains($h,'&lt;b&gt;取引先&lt;/b&gt;')], [false,true,false,true]);
t('他の社員（未確定）は出ない', str_contains($h,'555円'), false);
t('印刷の案内（A4縦・背景のグラフィック）', [str_contains($h,'縦向き'),str_contains($h,'背景のグラフィック')], [true,true]);
$e=$doc([],false);
t('確定前の個別印刷は案内のみ', [str_contains($e,'確定済みの月だけ印刷できます'),str_contains($e,'tp-sheet')], [true,false]);
t('確定済み全員分で対象なし', str_contains($doc([],true),'確定済みの社員はいません'), true);
t('URL', [str_contains(P::url('2026-10'),'action=ims_travel_print'),str_contains(P::url('2026-10',5),'user_id=5')], [true,true]);
// ボタンは確定済みの月だけ
ob_start(); P::render_button(1,'2026-10'); $b=ob_get_clean(); ob_start(); P::render_button(3,'2026-10'); $n=ob_get_clean();
t('ボタンは確定済みだけ', [str_contains($b,'交通費の明細を印刷・PDF保存'),$n], [true,'']);
// 事業別のまとめの結合
$m=P::merge_summary(['rows'=>[['name'=>'A','color'=>'#111','amount'=>100,'count'=>1]]],['rows'=>[['name'=>'B','color'=>'#222','amount'=>50,'count'=>1],['name'=>'A','color'=>'#111','amount'=>20,'count'=>1]]]);
t('merge_summary', $m, [['name'=>'A','color'=>'#111','commute'=>100,'vehicle'=>20],['name'=>'B','color'=>'#222','commute'=>0,'vehicle'=>50]]);
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
