<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static function can_manage_masters(): bool { return true; } public static function can_run_closing(): bool { return true; } public static function can_manage_users(): bool { return true; } public static function can_approve(): bool { return true; } }
  final class UserRepository { public static function get_first_approver_id(int $u): ?int { return null; } }
}
namespace IMS\Module\Attendance {
  // 給与スナップショットの元データ（01のテーブル）はこのテストの対象外
  final class SalarySnapshotRepository { public static function salary_rows(int $u, string $d): array { return []; } public static function allowance_rows(int $u, string $d): array { return []; } public static function values_for_month(int $u, string $ym): array { return ['base_salary'=>null,'allowances_json'=>'{}']; } }
  // 最終承認で月の合計を計算し直す（5y-9・A4）元の勤務表データも、このテストの対象外（打刻なしの月として扱う）
  final class AttendanceGridService { public static function month_data(int $u, string $ym): array { return ['days' => []]; } }
}
namespace {
// 4s 事業別集計のスナップショット（実DB）：最終承認で固定・確定後は固定値・取り消しで空に戻る
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
class WP_Error { public $code; public $msg; function __construct($c,$m,$d=null){$this->code=$c;$this->msg=$m;} function get_error_code(){return $this->code;} function get_error_message(){return $this->msg;} }
function is_wp_error($x){ return $x instanceof \WP_Error; }
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
function current_time($f){ return '2026-11-05 10:00:00'; }
$FILTERS=[]; function add_filter($n,$cb,$p=10,$a=1){ global $FILTERS; $FILTERS[$n][]=[$cb,$a]; }
function apply_filters($n,$v,...$args){ global $FILTERS; foreach($FILTERS[$n]??[] as [$cb,$a]) $v=$cb($v,...array_slice($args,0,$a-1)); return $v; }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Attendance\MonthlySummaryService as M;
use IMS\Module\Attendance\MonthlySummaryRepository as R;
use IMS\Module\Travel\StatementExpenses as S;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','monthly_summary','monthly_confirmation_cancellations','businesses'] as $t) $wpdb->query("DELETE FROM wp_$t");
add_filter('ims_monthly_summary_final_snapshot',[S::class,'snapshot_filter'],10,3);
\IMS\Module\Attendance\ConfirmationCancelSettings::update(true);
$wpdb->insert('wp_businesses',['business_code'=>'a','business_name'=>'本社業務','color_code'=>'#1E3A5F','is_active'=>1,'sort_order'=>1]);
$b1=(int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses');
$ins=function($uid,$date,$type,$amt) use($wpdb,$b1){ $wpdb->insert('wp_travel_expenses',['user_id'=>$uid,'work_date'=>$date,'expense_type'=>$type,'commute_type'=>$type==='commute'?'round_trip':null,'business_id'=>$b1,'distance_km'=>10,'unit_price'=>27,'amount'=>$amt]); };
$ins(2,'2026-10-01','commute',648); $ins(2,'2026-10-02','commute',648); $ins(2,'2026-10-03','vehicle_rental',357);
$wpdb->insert('wp_monthly_summary',['user_id'=>2,'target_year_month'=>'2026-10','status'=>'checked']);
$code=fn($r)=>is_wp_error($r)?$r->get_error_code():'ok';
$snap=fn()=>$wpdb->get_var("SELECT snapshot_travel FROM wp_monthly_summary WHERE user_id=2 AND target_year_month='2026-10'");
$tot=fn(array $x)=>[$x['commute']['total'],$x['vehicle']['total']];

// 確定前は実データ
t('確定前は実データ（スナップショットなし）', [$snap(),$tot(S::filter(null,2,'2026-10'))], [null,[1296,357]]);
// 最終承認でスナップショットが記録される
t('最終承認できる', $code(M::final_approve(1,2,'2026-10')), 'ok');
$d=\IMS\Module\Travel\StatementExpensesCalculator::decode_snapshot($snap());
t('スナップショットが記録される（通勤1296・借り上げ357）', [$d!==null,$d['commute']['total'],$d['vehicle']['total'],$d['commute']['rows'][0]['name']], [true,1296,357,'本社業務']);
t('状態は確定', $wpdb->get_var("SELECT status FROM wp_monthly_summary WHERE user_id=2"), 'confirmed');
// 確定後は、実データが変わっても集計表は固定値
$ins(2,'2026-10-04','commute',648);
t('実データは増えた', S::live(2,'2026-10')['commute']['total'], 1944);
t('確定後はスナップショット（固定値）を返す', $tot(S::filter(null,2,'2026-10')), [1296,357]);
// 取り消しで空に戻り、実データに戻る
t('確定を取り消す', $code(M::cancel_confirmation(1,2,'2026-10','checked','誤り')), 'ok');
t('取り消すとスナップショットは空', $snap(), null);
t('取り消し後は実データ（増えた分を含む）', $tot(S::filter(null,2,'2026-10')), [1944,357]);
// もう一度最終承認すると、その時点で固定し直す
t('もう一度最終承認', $code(M::final_approve(1,2,'2026-10')), 'ok');
t('固定し直した値（1944）', $tot(S::filter(null,2,'2026-10')), [1944,357]);
// 本人に差し戻す戻し先でも空
M::cancel_confirmation(1,2,'2026-10','rejected_by_admin','直す');
t('本人に差し戻すときも空', $snap(), null);
// 4s より前に確定した月（スナップショットなし）・形の違うスナップショットは実データ
$wpdb->query("UPDATE wp_monthly_summary SET status='confirmed', snapshot_travel=NULL WHERE user_id=2");
t('確定済みでもスナップショットが無ければ実データ', $tot(S::filter(null,2,'2026-10')), [1944,357]);
// （json列は不正なJSONそのものを保存できない。形が違うJSONの扱いを確認する）
$wpdb->query("UPDATE wp_monthly_summary SET snapshot_travel='{\"version\":2}'");
t('知らない版のスナップショットは実データ', $tot(S::filter(null,2,'2026-10')), [1944,357]);
// 最終承認以外の状態ではスナップショットがあっても使わない
$wpdb->query("UPDATE wp_monthly_summary SET status='checked', snapshot_travel='".\IMS\Module\Travel\StatementExpensesCalculator::encode_snapshot(['commute'=>['rows'=>[],'total'=>1,'unset_count'=>0],'vehicle'=>['rows'=>[],'total'=>2,'unset_count'=>0]])."'");
t('確定前の状態ではスナップショットを使わない', $tot(S::filter(null,2,'2026-10')), [1944,357]);
// 他の社員の最終承認は影響しない
$wpdb->insert('wp_monthly_summary',['user_id'=>3,'target_year_month'=>'2026-10','status'=>'checked']);
M::final_approve(1,3,'2026-10');
t('記録は社員ごと（社員3は交通費なし＝0円）', [\IMS\Module\Travel\StatementExpensesCalculator::decode_snapshot($wpdb->get_var("SELECT snapshot_travel FROM wp_monthly_summary WHERE user_id=3"))['commute']['total']], [0]);
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
