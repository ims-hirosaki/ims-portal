<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
}

namespace IMS\Module\User { final class MasterRepository { public static $rows=[]; public static function all(string $t, bool $i=true): array { return self::$rows; } } }
namespace IMS\Module\Attendance {
  final class RemoteAllowanceRepository { public static $rates=null; public static function rates_for_month(string $ym): ?array { return self::$rates; } }
  final class MonthlySummaryRepository { public static $row=null; public static function find(int $u,string $ym): ?array { return self::$row; } }
  final class AttendanceGridService { public static $days=[]; public static function month_data(int $u,string $ym): array { return ['days'=>self::$days]; } }
  final class SalarySnapshotRepository { public static $values=['base_salary'=>null,'allowances_json'=>'{}']; public static $calls=0; public static function values_for_month(int $u,string $ym): array { self::$calls++; return self::$values; } }
}
namespace {
define('ABSPATH','/');
class WP_User { public $ID; public $display_name; function __construct($id,$n){$this->ID=$id;$this->display_name=$n;} }
function get_userdata($i){ return new WP_User($i,'佐藤 一郎'); } function get_user_meta($i,$k,$s){ return 'E001'; }
function esc_html($s){ return htmlspecialchars((string)$s,ENT_QUOTES); } function esc_attr($s){ return esc_html($s); }
$EXPENSES=null; function apply_filters($n,$v,...$a){ global $EXPENSES; return $n==='ims_monthly_statement_expenses' ? $EXPENSES : $v; }
foreach (['AttendanceFlagCalculator','RemoteWorkCalculator','RemoteAllowanceCalculator','WeeklyOvertimeCalculator','MonthlySummaryCalculator','AttendancePrintCalculator','MonthlyStatementCalculator','MonthlyStatementView'] as $c) require IMS_SMOKE_ROOT."/src/Module/Attendance/$c.php";
use IMS\Module\Attendance as A; use IMS\Module\Attendance\MonthlyStatementCalculator as C;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
$days=['2026-09-01'=>['attendance_flag'=>'none','clock_in_minutes'=>540,'actual_minutes'=>480,'rounded_actual_minutes'=>480,'overtime_legal_min'=>0,'overtime_illegal_min'=>0,'late_night_minutes'=>0],
       '2026-09-02'=>['attendance_flag'=>'hourly_leave','clock_in_minutes'=>600,'hourly_leave_minutes'=>120,'actual_minutes'=>480,'rounded_actual_minutes'=>360,'overtime_legal_min'=>0,'overtime_illegal_min'=>0,'late_night_minutes'=>0],
       '2026-09-03'=>['attendance_flag'=>'hourly_leave','clock_in_minutes'=>540,'hourly_leave_minutes'=>60,'actual_minutes'=>480,'rounded_actual_minutes'=>420,'overtime_legal_min'=>0,'overtime_illegal_min'=>0,'late_night_minutes'=>0],
       '2026-09-04'=>['attendance_flag'=>'paid_leave','clock_in_minutes'=>null,'actual_minutes'=>480,'rounded_actual_minutes'=>null,'overtime_legal_min'=>0,'overtime_illegal_min'=>0,'late_night_minutes'=>0]];
$stored=['status'=>'submitted','total_work_days'=>99,'total_actual_minutes'=>1,'total_overtime_legal'=>2,'total_overtime_illegal'=>3,'total_late_night_min'=>4,'total_paid_leave_days'=>'1.5'];
// totals
$r=C::totals(null,$days); t('未提出：参考値', [$r['is_final'],$r['total_work_days'],$r['total_actual_minutes'],$r['total_paid_leave_days']], [false,3,1920,1.0]);
foreach (['submitted'=>'提出済み','checked'=>'チェック済み'] as $st=>$label) {
  $r=C::totals(['status'=>$st]+$stored,$days); t($label.'：今の日別から計算（最終承認で保存する値と同じ。A55）', [$r['is_final'],array_diff_key($r,['is_final'=>1])], [true,A\MonthlySummaryCalculator::aggregate($days)]);
}
$r=C::totals(['status'=>'confirmed']+$stored,$days); t('確定済み：保存した値', [$r['is_final'],$r['total_work_days'],$r['total_paid_leave_days']], [true,99,1.5]);
$r=C::totals(['status'=>'rejected_by_checker']+$stored,$days); t('差し戻し中：参考値', [$r['is_final'],$r['total_work_days']], [false,3]);
$r=C::totals(['status'=>'draft','total_actual_minutes'=>null],$days); t('draft行：参考値', $r['is_final'], false);
t('時間休', C::hourly_leave($days), ['days'=>2,'minutes'=>180]);
// salary
$masters=[['id'=>3,'allowance_name'=>'皆勤手当'],['id'=>1,'allowance_name'=>'役付き手当'],['id'=>2,'allowance_name'=>'家族手当（無効化）']];
$conf=['status'=>'confirmed','snapshot_base_salary'=>'215000','snapshot_allowances'=>'{"1":10000,"3":5000,"9":700}'];
$r=C::salary($conf,$masters);
t('給与：記録あり', $r['recorded'], true);
t('給与：基本給', $r['base_salary'], 215000);
t('給与：マスタ順・未設定手当は出さない・削除済みは末尾', $r['allowances'], [['name'=>'皆勤手当','amount'=>5000],['name'=>'役付き手当','amount'=>10000],['name'=>'（削除された手当）','amount'=>700]]);
t('給与：小計', $r['subtotal'], 230700);
t('給与：確定前は出さない', C::salary(['status'=>'checked']+$conf,$masters)['recorded'], false);
t('給与：3g以前の確定月（記録なし）', C::salary(['status'=>'confirmed','snapshot_base_salary'=>null,'snapshot_allowances'=>null],$masters)['recorded'], false);
t('給与：手当なし', C::salary(['status'=>'confirmed','snapshot_base_salary'=>'200000','snapshot_allowances'=>'{}'],$masters)['subtotal'], 200000);
t('給与：基本給履歴なし', C::salary(['status'=>'confirmed','snapshot_base_salary'=>null,'snapshot_allowances'=>'{"1":10000}'],$masters)['subtotal'], 10000);
t('給与：未確定', C::salary(null,$masters)['recorded'], false);
t('円', C::yen(215000), '215,000円'); t('日 1.5', C::days_label(1.5), '1.5日'); t('日 2.0', C::days_label(2.0), '2日'); t('日 0', C::days_label(0.0), '0日');
// 描画
IMS\Module\User\MasterRepository::$rows=$masters; A\AttendanceGridService::$days=$days;
A\MonthlySummaryRepository::$row=$conf+$stored; $conf2=$conf+$stored; $conf2['status']='confirmed'; A\MonthlySummaryRepository::$row=$conf2;
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画：社員番号・氏名', str_contains($h,'E001') && str_contains($h,'佐藤 一郎'), true);
t('描画：基本給', str_contains($h,'215,000円'), true);
t('描画：小計', str_contains($h,'230,700円'), true);
t('描画：確定値（参考値バッジなし）', str_contains($h,'未提出のため参考値'), false);
t('描画：時間休', str_contains($h,'2日（3時間00分）'), true);
t('描画：交通費は準備中', str_contains($h,'準備中'), true);
A\MonthlySummaryRepository::$row=null;
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画：未提出・給与が未登録なら給与は出さない', str_contains($h,'未提出のため参考値') && str_contains($h,'基本給・手当がまだ登録されていない') && !str_contains($h,'円'), true);
// 総支給額（4i）
$sal=C::salary($conf,$masters); // 小計 230,700
$exp=['commute'=>['total'=>12960],'vehicle'=>['total'=>5250]];
t('総支給額：基本給＋手当＋交通費＋借り上げ', C::gross_total($sal,$exp), 230700+12960+5250);
t('総支給額：04が無ければ給与のみ', C::gross_total($sal,null), 230700);
t('総支給額：給与が未記録（最終承認前）は出さない', C::gross_total(C::salary(null,$masters),$exp), null);
// 描画（04あり）
$EXPENSES=['commute'=>['rows'=>[['name'=>'本社業務','color'=>'#1E3A5F','amount'=>9720,'count'=>15],['name'=>'氷河期事業','color'=>'#2E7D32','amount'=>3240,'count'=>5],['name'=>'事業未設定','color'=>null,'amount'=>0,'count'=>0]],'total'=>12960,'unset_count'=>2],
           'vehicle'=>['rows'=>[['name'=>'<b>x</b>','color'=>'#2E7D32','amount'=>5250,'count'=>3]],'total'=>5250,'unset_count'=>0]];
A\MonthlySummaryRepository::$row=$conf2;
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画（04あり）：事業別内訳', [str_contains($h,'本社業務（15件）'),str_contains($h,'9,720円'),str_contains($h,'氷河期事業（5件）')], [true,true,true]);
t('描画（04あり）：合計', [str_contains($h,'12,960円'),str_contains($h,'5,250円')], [true,true]);
t('描画（04あり）：総支給額', str_contains($h,'248,910円'), true);
t('描画（04あり）：未設定の注意', str_contains($h,'事業が未設定の記録が2件'), true);
t('描画（04あり）：準備中の文言は出ない', str_contains($h,'準備中'), false);
t('描画（04あり）：提出済み以降は交通費・借り上げにも参考値の印なし', substr_count($h,'未提出のため参考値'), 0);
A\MonthlySummaryRepository::$row=null;
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画（04あり）：未提出は勤務のまとめ・交通費・借り上げの3か所に参考値の印（4ae）', substr_count($h,'未提出のため参考値'), 3);
A\MonthlySummaryRepository::$row=['status'=>'rejected_by_admin']+$stored;
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画（04あり）：差し戻し中も参考値の印', substr_count($h,'未提出のため参考値'), 3);
A\MonthlySummaryRepository::$row=$conf2;
t('描画（04あり）：エスケープ', [str_contains($h,'<b>x</b>'),str_contains($h,'&lt;b&gt;x&lt;/b&gt;')], [false,true]);
A\MonthlySummaryRepository::$row=null;
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画（04あり・最終承認前・給与未登録）：総支給額は出さない', [str_contains($h,'総支給額は表示できません'),str_contains($h,'248,910円')], [true,false]);
$EXPENSES=['commute'=>['rows'=>[],'total'=>0,'unset_count'=>0],'vehicle'=>['rows'=>[],'total'=>0,'unset_count'=>0]];
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画（記録なし）', substr_count($h,'この月の記録はありません'), 2);
// 4af 最終承認前は、今の給与設定から見込みを出す
$EXPENSES=['commute'=>['rows'=>[],'total'=>12960,'unset_count'=>0],'vehicle'=>['rows'=>[],'total'=>5250,'unset_count'=>0]];
$est=['base_salary'=>215000,'allowances_json'=>'{"2":3000,"1":12700}'];
$e=C::salary(null,$masters,$est);
t('見込み：未提出でも金額を出す', [$e['recorded'],$e['is_estimate'],$e['base_salary'],$e['subtotal']], [true,true,215000,230700]);
t('見込み：手当は手当マスタの順（ID 1→2）', array_column($e['allowances'],'name'), ['役付き手当','家族手当（無効化）']);
t('見込み：チェック承認済み（最終承認前）も見込み', C::salary(['status'=>'checked']+$conf,$masters,$est)['is_estimate'], true);
t('見込み：確定済みの月は記録した値（見込みを渡しても使わない）', [C::salary($conf,$masters,['base_salary'=>999,'allowances_json'=>'{}'])['base_salary'],C::salary($conf,$masters,$est)['is_estimate']], [(int)$conf['snapshot_base_salary'],false]);
t('見込み：3gより前の確定月（記録なし）は見込みも出さない', C::salary(['status'=>'confirmed','snapshot_base_salary'=>null,'snapshot_allowances'=>null],$masters,$est)['recorded'], false);
t('見込み：基本給も手当も未登録なら出さない', C::salary(null,$masters,['base_salary'=>null,'allowances_json'=>'{}'])['recorded'], false);
t('見込み：手当だけ登録', C::salary(null,$masters,['base_salary'=>null,'allowances_json'=>'{"1":10000}'])['subtotal'], 10000);
t('見込み：総支給額も見込みで出る', C::gross_total($e,$EXPENSES), 230700+12960+5250);
t('確定済みは is_estimate=false', C::salary($conf,$masters)['is_estimate'], false);
// 描画：未提出（見込み）
A\SalarySnapshotRepository::$values=$est; A\MonthlySummaryRepository::$row=null;
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画（見込み）：給与・手当と総支給額に見込みの印', substr_count($h,'最終承認前のため見込み'), 2);
t('描画（見込み）：基本給と総支給額', [str_contains($h,'215,000円'),str_contains($h,'248,910円')], [true,true]);
t('描画（見込み）：見込みの説明', [str_contains($h,'今の給与・手当の設定'),str_contains($h,'見込みの金額です')], [true,true]);
// 描画：確定済みは給与設定を読まない・見込みの印も出ない
A\SalarySnapshotRepository::$calls=0; A\MonthlySummaryRepository::$row=$conf2;
ob_start(); A\MonthlyStatementView::render(1,'2026-09'); $h=ob_get_clean();
t('描画（確定済み）：見込みの印なし・給与設定を読まない', [str_contains($h,'見込み'),A\SalarySnapshotRepository::$calls], [false,0]);
// 5ac-4 在宅ワーク手当
$DAY=['attendance_flag'=>'none','clock_in_minutes'=>540,'actual_minutes'=>480,'rounded_actual_minutes'=>480,'overtime_legal_min'=>0,'overtime_illegal_min'=>0,'late_night_minutes'=>0];
A\AttendanceGridService::$days=['a'=>$DAY+['remote_work'=>'full'],'b'=>$DAY+['remote_work'=>'full'],'c'=>$DAY+['remote_work'=>'half']];
$draw=function($row,$rates){ A\MonthlySummaryRepository::$row=$row; A\RemoteAllowanceRepository::$rates=$rates; ob_start(); A\MonthlyStatementView::render(1,'2026-09'); return ob_get_clean(); };
t('在宅：手当が無い月は総支給額が変わらない', C::gross_total($e,$EXPENSES,0), 248910);
$h=$draw(null,['full'=>250,'half'=>100]);
t('在宅（見込み）：内訳・日数・総支給額・印', [str_contains($h,'完全在宅（2日 × 250円）'),str_contains($h,'半日在宅（1日 × 100円）'),str_contains($h,'600円'),str_contains($h,'完全在宅 2日／半日在宅 1日'),str_contains($h,'249,510円'),substr_count($h,'最終承認前のため見込み')], [true,true,true,true,true,3]);
$h=$draw(null,null);
t('在宅：日額が未設定', [str_contains($h,'日額がまだ設定されていない'),str_contains($h,'248,910円')], [true,true]);
$h=$draw(['snapshot_remote_allowance'=>'{"full_days":2,"half_days":0,"full_rate":300,"half_rate":0,"amount":600}']+$conf2,['full'=>999,'half'=>999]);
t('在宅（確定済み）：記録した値を使う', [str_contains($h,'完全在宅（2日 × 300円）'),str_contains($h,'249,510円'),str_contains($h,'999'),str_contains($h,'見込み')], [true,true,false,false]);
$h=$draw($conf2,['full'=>999,'half'=>999]);
t('在宅（確定済み・記録なし）：手当を足さない', [str_contains($h,'在宅ワーク手当'),str_contains($h,'248,910円')], [false,true]);
echo $f? "FAILED $f\n" : "ALL PASS\n"; exit($f?1:0);
}
