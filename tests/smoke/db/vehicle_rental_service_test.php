<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
}
namespace IMS\Support {
  final class Capabilities { public static function can_manage_masters(): bool { return true; } public static function can_run_closing(): bool { return true; } public static function can_manage_users(): bool { return true; } public static function can_approve(): bool { return true; } }
  final class UserRepository {
    public static $price = [1 => 0.0, 2 => 30.0];
    public static function get_travel_unit_price(int $u): float { return self::$price[$u] ?? 0.0; } public static function get_commute_one_way_km(int $u): float { return 0.0; }
    public static function get_first_approver_id(int $u): ?int { return null; }
  }
}
namespace IMS\Module\Attendance { }
namespace {
// 4h 車両借り上げ（実DB）：追加・削除・ロック・他人の分は触れない・タブの描画
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
class WP_Error { public $code; public $msg; function __construct($c,$m,$d=null){$this->code=$c;$this->msg=$m;} function get_error_code(){return $this->code;} function get_error_message(){return $this->msg;} }
function is_wp_error($x){ return $x instanceof \WP_Error; }
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
function current_time($f){ return '2026-10-05 10:00:00'; } function add_filter(...$a){}
function esc_html($s){ return htmlspecialchars((string)$s,ENT_QUOTES); } function esc_attr($s){ return esc_html($s); } function esc_url($s){ return esc_html($s); }
function add_query_arg($a,$u=''){ return $u.'?'.http_build_query($a); } function home_url($p){ return 'https://x'.$p; }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Travel\VehicleRentalService as S;
use IMS\Module\Travel\VehicleTabView as V;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
foreach (['travel_expenses','monthly_summary','businesses','gasoline_price_history','ims_travel_condition_history'] as $t) $wpdb->query("DELETE FROM wp_$t");
$mk=function($n,$c,$s,$active=1) use($wpdb){ $wpdb->insert('wp_businesses',['business_code'=>$n,'business_name'=>$n,'color_code'=>$c,'is_active'=>$active,'sort_order'=>$s]); return (int)$wpdb->get_var('SELECT MAX(business_id) FROM wp_businesses'); };
$b1=$mk('本社業務','#1E3A5F',1); $b2=$mk('氷河期事業','#2E7D32',2); $bx=$mk('停止中','#999999',3,0);
$wpdb->insert('wp_gasoline_price_history',['unit_price'=>'21.00','apply_from'=>'2026-01','affected_count'=>0,'changed_by'=>1,'changed_at'=>'2026-01-01 00:00:00']);
$in=fn($o=[])=>$o+['date'=>'2026-10-03','route_from'=>'自宅','route_to'=>'取引先','distance_km'=>'8.5','is_round_trip'=>1,'business_id'=>$b2];
$code=fn($r)=>is_wp_error($r)?$r->get_error_code():'ok';
$cnt=fn($uid)=>(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_travel_expenses WHERE user_id=$uid AND expense_type='vehicle_rental'");

t('追加できる', $code(S::create(1,$in())), 'ok');
$row=$wpdb->get_row("SELECT * FROM wp_travel_expenses WHERE user_id=1");
t('保存内容（組織共通単価21円・往復17km）', [$row['expense_type'],$row['unit_price'],$row['amount'],$row['distance_km'],$row['is_round_trip'],$row['business_id']], ['vehicle_rental','21.00','357','8.50','1',(string)$b2]);
S::create(2,$in());
t('社員個別の単価を優先', $wpdb->get_var("SELECT unit_price FROM wp_travel_expenses WHERE user_id=2"), '30.00');
t('事業なしは保存できない（§7.1）', [$code(S::create(1,$in(['business_id'=>0]))),$cnt(1)], ['validation',1]);
t('停止中の事業は選べない', $code(S::create(1,$in(['business_id'=>$bx]))), 'validation');
t('距離0は不可', $code(S::create(1,$in(['distance_km'=>'0']))), 'validation');

$id=(int)$wpdb->get_var("SELECT id FROM wp_travel_expenses WHERE user_id=1");
$other=(int)$wpdb->get_var("SELECT id FROM wp_travel_expenses WHERE user_id=2");
t('他人の借り上げは削除できない', [$code(S::delete(1,$other)),$cnt(2)], ['not_found',1]);
$wpdb->insert('wp_travel_expenses',['user_id'=>1,'work_date'=>'2026-10-04','expense_type'=>'commute','commute_type'=>'round_trip','distance_km'=>24.8,'unit_price'=>27,'amount'=>648]);
$cid=(int)$wpdb->get_var("SELECT MAX(id) FROM wp_travel_expenses");
t('通勤レコードは借り上げ削除では消せない', [$code(S::delete(1,$cid)),(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_travel_expenses WHERE id=$cid")], ['not_found',1]);

// タブ描画
$render=function() { ob_start(); V::render(1,'2026-10','2026-10-01','2026-10-31'); return ob_get_clean(); };
S::create(1,$in(['business_id'=>$b1,'distance_km'=>'10','is_round_trip'=>0,'route_to'=>'<b>x</b>']));
$h=$render();
t('追加フォームと削除ボタンがある', [str_contains($h,'id="tv-vehicle-form"'),substr_count($h,'class="tv-delete"')], [true,2]);
t('事業ごとの見出しと小計', [str_contains($h,'本社業務 の小計（1件）'),str_contains($h,'氷河期事業 の小計（1件）'),str_contains($h,'357円'),str_contains($h,'210円')], [true,true,true,true]);
t('月の合計 567円', str_contains($h,'567円'), true);
t('事業のチップ', [str_contains($h,'すべての事業'),preg_match_all('/class="tv-chip[" ]/',$h)], [true,3]);
t('停止中の事業はフォームの選択肢にない', str_contains($h,'停止中'), false);
t('エスケープ', [str_contains($h,'<b>x</b>'),str_contains($h,'&lt;b&gt;x&lt;/b&gt;')], [false,true]);
$_GET['biz']=(string)$b2; $h=$render();
t('絞り込み：氷河期のみ', [str_contains($h,'氷河期事業 の小計'),str_contains($h,'本社業務 の小計')], [true,false]);
unset($_GET['biz']);

// 修正（4m）
$row=fn($i)=>$wpdb->get_row("SELECT work_date,route_from,route_to,distance_km,is_round_trip,business_id,amount,unit_price FROM wp_travel_expenses WHERE id=$i");
t('修正できる（片道に・距離と事業を変える）', $code(S::update(1,$id,$in(['route_to'=>'新しい訪問先','distance_km'=>'12','is_round_trip'=>0,'business_id'=>$b1,'date'=>'2026-10-07']))), 'ok');
$r=$row($id);
t('修正内容（12km×21円＝252円・日付・事業）', [$r['route_to'],$r['distance_km'],$r['is_round_trip'],$r['business_id'],$r['work_date'],$r['amount']], ['新しい訪問先','12.00','0',(string)$b1,'2026-10-07','252']);
t('単価は保存済みのまま変わらない', $r['unit_price'], '21.00');
\IMS\Module\Travel\CalcSettings::update_rounding_mode('ceil');
S::update(1,$id,$in(['distance_km'=>'12.2','is_round_trip'=>0,'business_id'=>$b1]));
t('丸め設定は修正時の計算にも使う（13km×21）', $row($id)['amount'], '273');
\IMS\Module\Travel\CalcSettings::update_rounding_mode('floor');
t('修正でも事業は必須', [$code(S::update(1,$id,$in(['business_id'=>0]))),$row($id)['business_id']], ['validation',(string)$b1]);
t('修正でも停止中の事業へは変えられない', $code(S::update(1,$id,$in(['business_id'=>$bx]))), 'validation');
t('修正：他人の借り上げは直せない', [$code(S::update(1,$other,$in())),$row($other)['route_to']], ['not_found','取引先']);
t('修正：通勤レコードは直せない', $code(S::update(1,$cid,$in())), 'not_found');
// 今の事業が停止中でも、その事業のままなら他の項目は直せる
$wpdb->query("UPDATE wp_travel_expenses SET business_id=$bx WHERE id=$id");
t('停止中の事業のままなら他の項目を直せる', [$code(S::update(1,$id,$in(['business_id'=>$bx,'route_from'=>'本社']))),$row($id)['route_from']], ['ok','本社']);
$wpdb->query("UPDATE wp_travel_expenses SET business_id=$b1 WHERE id=$id");
// 月をまたぐ移動：移動先の月度が提出済みなら不可
$wpdb->insert('wp_monthly_summary',['user_id'=>1,'target_year_month'=>'2026-11','status'=>'submitted']);
t('提出済みの月度へは動かせない', [$code(S::update(1,$id,$in(['business_id'=>$b1,'date'=>'2026-11-05']))),$row($id)['work_date']], ['month_locked','2026-10-03']);
$wpdb->query("DELETE FROM wp_monthly_summary");
// タブに修正ボタン（初期値つき）
$h=$render();
t('修正ボタンと初期値', [str_contains($h,'class="tv-edit"'),str_contains($h,'data-km="8.50"'),str_contains($h,'data-business="'.$b1.'"')], [true,true,true]);

// 削除
t('削除できる', [$code(S::delete(1,$id)),$cnt(1)], ['ok',1]);

// 提出済みはロック（追加・削除・フォーム非表示）
$wpdb->insert('wp_monthly_summary',['user_id'=>1,'target_year_month'=>'2026-10','status'=>'submitted']);
$left=(int)$wpdb->get_var("SELECT id FROM wp_travel_expenses WHERE user_id=1 AND expense_type='vehicle_rental'");
t('提出済みは追加できない', [$code(S::create(1,$in())),$cnt(1)], ['month_locked',1]);
t('提出済みは修正できない', [$code(S::update(1,$left,$in())),$row($left)['route_to']], ['month_locked',$row($left)['route_to']]);
t('提出済みは削除できない', [$code(S::delete(1,$left)),$cnt(1)], ['month_locked',1]);
$h=$render();
t('提出済みはフォーム・修正・削除ボタンが出ない', [str_contains($h,'tv-vehicle-form'),str_contains($h,'class="tv-delete"'),str_contains($h,'class="tv-edit"')], [false,false,false]);
$wpdb->query("UPDATE wp_monthly_summary SET status='confirmed' WHERE user_id=1");
t('確定後も削除できない', $code(S::delete(1,$left)), 'month_locked');
$wpdb->query("UPDATE wp_monthly_summary SET status='rejected_by_admin' WHERE user_id=1");
t('差し戻し後は削除できる', $code(S::delete(1,$left)), 'ok');

// 4aa 単価はその日の月度に効いている組織共通単価（11月度から25円を予約。今日は10月度）
$wpdb->insert('wp_gasoline_price_history',['unit_price'=>'25.00','apply_from'=>'2026-11','affected_count'=>0,'changed_by'=>1,'changed_at'=>'2026-10-01 00:00:00']);
S::create(1,$in(['date'=>'2026-10-20']));
S::create(1,$in(['date'=>'2026-11-02']));
$p=fn($d)=>$wpdb->get_row("SELECT id,unit_price,amount FROM wp_travel_expenses WHERE user_id=1 AND expense_type='vehicle_rental' AND work_date='$d'");
t('10月度の借り上げは今の単価（17km×21）', [$p('2026-10-20')['unit_price'],$p('2026-10-20')['amount']], ['21.00','357']);
t('11月度の借り上げは予約の単価（17km×25）', [$p('2026-11-02')['unit_price'],$p('2026-11-02')['amount']], ['25.00','425']);
$mv=(int)$p('2026-10-20')['id'];
S::update(1,$mv,$in(['date'=>'2026-10-25']));
t('同じ月度の中で日付を変えても単価はそのまま', $row($mv)['unit_price'], '21.00');
S::update(1,$mv,$in(['date'=>'2026-11-05']));
t('別の月度へ動かすと動かした先の単価（17km×25）', [$row($mv)['unit_price'],$row($mv)['amount']], ['25.00','425']);
S::update(2,$other,$in(['date'=>'2026-11-05']));
t('個別単価の社員は月度を動かしても個別単価', $row($other)['unit_price'], '30.00');
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
