<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static $closing=true; public static function can_run_closing(): bool { return self::$closing; } public static function can_manage_users(): bool { return true; } public static function can_approve(): bool { return true; } }
}
namespace IMS\Module\User {
  final class EmployeeRepository { public static function list_employees(bool $i=false): array { return array_map(fn($id)=>new \WP_User($id), [3,1,2,4]); } }
}
namespace {
// 4k 交通費CSVの出力対象（実DB）：確定済みの社員だけ・社員番号順・期間内だけ・他人の分は混ざらない
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
class WP_User { public $ID; public $display_name; function __construct($id){ $this->ID=$id; $this->display_name=[1=>'佐藤',2=>'鈴木',3=>'=cmd',4=>'高橋'][$id]; } }
function get_user_meta($id,$k,$s){ return [1=>'E001',2=>'E002',3=>'E000',4=>''][$id]; }
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
function add_filter(...$a){}
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Travel\TravelCsvExportService as S;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','monthly_summary','businesses'] as $t) $wpdb->query("DELETE FROM wp_$t");
$wpdb->insert('wp_businesses',['business_code'=>'honsha','business_name'=>'本社業務','color_code'=>'#1E3A5F','is_active'=>1,'sort_order'=>1]);
$b1=(int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses');
$st=function($uid,$s) use($wpdb){ $wpdb->insert('wp_monthly_summary',['user_id'=>$uid,'target_year_month'=>'2026-10','status'=>$s]); };
$st(1,'confirmed'); $st(2,'checked'); $st(3,'confirmed'); $st(4,'confirmed');
$ins=function($uid,$date,$type,$bid,$amt,$extra=[]) use($wpdb,$b1){ $wpdb->insert('wp_travel_expenses',$extra+['user_id'=>$uid,'work_date'=>$date,'expense_type'=>$type,'commute_type'=>$type==='commute'?'round_trip':null,'business_id'=>$bid,'distance_km'=>24.8,'unit_price'=>27,'amount'=>$amt]); };
$ins(1,'2026-10-02','commute',$b1,648); $ins(1,'2026-10-01','commute',$b1,648); $ins(1,'2026-10-02','vehicle_rental',$b1,357,['route_from'=>'自宅','route_to'=>'取引先','is_round_trip'=>1,'distance_km'=>8.5]);
$ins(1,'2026-09-30','commute',$b1,999); $ins(1,'2026-11-01','commute',$b1,999);   // 期間外
$ins(2,'2026-10-01','commute',$b1,555);                                           // 確定していない社員
$ins(3,'2026-10-01','commute',null,648);                                          // 事業未設定・氏名が数式
$ins(4,'2026-10-01','commute',$b1,648);                                           // 社員番号なし

t('確定済みの社員数だけ数える（行は読まない）', [S::collect('2026-10',false)['count'],S::collect('2026-10',false)['detail']], [3,[]]);
$r=S::collect('2026-10');
$names=array_values(array_unique(array_column($r['detail'],1))); sort($names);
t('明細：確定済みの社員だけ（未確定の社員2は入らない）', $names, ["'=cmd",'佐藤','高橋']);
t('明細：社員番号順（社員番号が空の人は先頭）→ 日付 → 通勤が借り上げより先', array_map(fn($x)=>$x[0].' '.$x[3].' '.$x[4], $r['detail']),
  [' 2026-10-01 通勤','E000 2026-10-01 通勤','E001 2026-10-01 通勤','E001 2026-10-02 通勤','E001 2026-10-02 車両借り上げ']);
t('明細：期間外は入らない', in_array('2026-09-30', array_column($r['detail'],3), true) || in_array('2026-11-01', array_column($r['detail'],3), true), false);
t('明細：事業未設定・数式の氏名', [$r['detail'][1][6],$r['detail'][1][1]], ['（未設定）',"'=cmd"]);
t('集計：社員 × 区分 × 事業', array_map(fn($x)=>$x[0].' '.$x[3].' '.$x[5].' '.$x[6].' '.$x[7], $r['summary']),
  [' 通勤 本社業務 1 648','E000 通勤 （未設定） 1 648','E001 通勤 本社業務 2 1296','E001 車両借り上げ 本社業務 1 357']);
$csv=S::csv('detail',$r['detail']);
t('CSV：BOM・見出し・行数', [substr($csv,0,3),substr_count($csv,"\r\n")], ["\xEF\xBB\xBF",6]);
t('ファイル名', [S::filename('detail','2026-10'),S::filename('summary','2026-10')], ['travel_detail_202610.csv','travel_summary_202610.csv']);
t('確定済みがなければ0件', S::collect('2026-11',false)['count'], 0);
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
