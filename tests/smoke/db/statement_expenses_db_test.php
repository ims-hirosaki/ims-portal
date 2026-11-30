<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace {
// 4i 集計表タブへの事業別内訳（実DB）：期間・本人分・通勤と借り上げの分離
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Travel\StatementExpenses as S;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','businesses'] as $t) $wpdb->query("DELETE FROM wp_$t");
$mk=function($n,$c,$s) use($wpdb){ $wpdb->insert('wp_businesses',['business_code'=>$n,'business_name'=>$n,'color_code'=>$c,'is_active'=>1,'sort_order'=>$s]); return (int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses'); };
$b1=$mk('本社業務','#1E3A5F',1); $b2=$mk('氷河期事業','#2E7D32',2);
$ins=function($uid,$date,$type,$bid,$amt) use($wpdb){ $wpdb->insert('wp_travel_expenses',['user_id'=>$uid,'work_date'=>$date,'expense_type'=>$type,'commute_type'=>$type==='commute'?'round_trip':null,'business_id'=>$bid,'distance_km'=>10,'unit_price'=>27,'amount'=>$amt]); };
$ins(1,'2026-10-01','commute',$b1,648); $ins(1,'2026-10-02','commute',$b1,648); $ins(1,'2026-10-03','commute',$b2,324); $ins(1,'2026-10-04','commute',null,648);
$ins(1,'2026-10-05','vehicle_rental',$b2,357); $ins(1,'2026-10-06','vehicle_rental',$b1,168);
$ins(1,'2026-09-30','commute',$b1,999); $ins(1,'2026-11-01','vehicle_rental',$b1,999); // 期間外
$ins(2,'2026-10-01','commute',$b1,999);                                                  // 他の社員
$r=S::filter(null,1,'2026-10');
t('通勤：事業別・未設定・合計', [array_column($r['commute']['rows'],'name'),array_column($r['commute']['rows'],'amount'),$r['commute']['total'],$r['commute']['unset_count']], [['本社業務','氷河期事業','事業未設定'],[1296,324,648],2268,1]);
t('借り上げ：事業別・合計（通勤とは別）', [array_column($r['vehicle']['rows'],'name'),$r['vehicle']['total']], [['本社業務','氷河期事業'],525]);
t('他の社員・期間外は入らない', [S::filter(null,3,'2026-10')['commute']['total'],S::filter(null,3,'2026-10')['vehicle']['total']], [0,0]);
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
