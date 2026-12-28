<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5ac-3 在宅ワーク手当の日額（03 §2.5）
define('ABSPATH', '/');
require dirname(__DIR__, 2) . '/src/Module/Attendance/RemoteAllowanceCalculator.php';
use IMS\Module\Attendance\RemoteAllowanceCalculator as C;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}

t('金額：正しい入力', array_map([C::class,'parse_amount'], ['250','０','1,000',' ２５０ ']), [250,0,1000,250]);
t('金額：正しくない入力', array_map([C::class,'parse_amount'], ['','-1','2.5','abc','1000000']), [null,null,null,null,null]);
t('月度', array_map([C::class,'parse_month'], ['2026-12','2026-13','2026-1','','0000-01']), ['2026-12',null,null,null,null]);

$h = [
  ['id'=>4,'full_amount'=>'400','half_amount'=>'200','apply_from'=>'2027-04'],
  ['id'=>3,'full_amount'=>'300','half_amount'=>'0','apply_from'=>'2027-01'],
  ['id'=>2,'full_amount'=>'350','half_amount'=>'150','apply_from'=>'2027-01'],
  ['id'=>1,'full_amount'=>'250','half_amount'=>'100','apply_from'=>'2026-12'],
];
t('適用前の月度は未設定', C::rates_for_month($h,'2026-11'), null);
t('適用を始める月度から', C::rates_for_month($h,'2026-12'), ['full'=>250,'half'=>100]);
t('同じ月度は後から登録したもの', C::rates_for_month($h,'2027-01'), ['full'=>300,'half'=>0]);
t('次の変更の前まで', C::rates_for_month($h,'2027-03'), ['full'=>300,'half'=>0]);
t('並び順によらない', C::rates_for_month(array_reverse($h),'2027-01'), ['full'=>300,'half'=>0]);
t('今後の日額', C::upcoming($h,'2026-12'), ['2027-01'=>['full'=>300,'half'=>0],'2027-04'=>['full'=>400,'half'=>200]]);
t('履歴なし', [C::rates_for_month([],'2026-12'),C::upcoming([],'2026-12')], [null,[]]);

// 5ac-4 手当の計算
$a=C::calculate(['full'=>3,'half'=>1],['full'=>250,'half'=>100]);
t('日数×日額', $a, ['full_days'=>3,'half_days'=>1,'full_rate'=>250,'half_rate'=>100,'amount'=>850,'is_unset'=>false]);
t('半日在宅が0円', C::calculate(['full'=>1,'half'=>5],['full'=>250,'half'=>0])['amount'], 250);
t('日額が未設定で在宅の日がある', array_intersect_key(C::calculate(['full'=>0,'half'=>1],null),['amount'=>1,'is_unset'=>1]), ['amount'=>0,'is_unset'=>true]);
t('在宅の日が無ければ未設定でもよい', C::calculate(['full'=>0,'half'=>0],null)['is_unset'], false);
t('0円で登録していれば未設定ではない', C::calculate(['full'=>1,'half'=>0],['full'=>0,'half'=>0])['is_unset'], false);
t('保存して読み戻しても同じ', C::from_json(C::to_json($a)), $a);
t('記録なし・壊れた記録', [C::from_json(null),C::from_json(''),C::from_json('{}')], [null,null,null]);
echo $f ? "\n$f FAILED\n" : "\nALL PASS\n"; exit($f?1:0);
