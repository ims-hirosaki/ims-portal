<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5ac-1 在宅の区分の判定（03 §3.6）
define('ABSPATH', '/');
$root = dirname(__DIR__, 2);
require $root . '/src/Module/Attendance/AttendanceFlagCalculator.php';
require $root . '/src/Module/Attendance/RemoteWorkCalculator.php';
use IMS\Module\Attendance\RemoteWorkCalculator as R;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}

// 選べる区分
foreach (['none','holiday_work','hourly_leave'] as $flag) t("選べる：$flag", R::options($flag), ['none','full','half']);
foreach (['half_day_am','half_day_pm'] as $flag) t("選べる：$flag", R::options($flag), ['none','half']);
foreach (['paid_leave','legal_substitute','scheduled_substitute'] as $flag) t("選べない：$flag", R::options($flag), []);

// 実際に効く区分・出社の有無 [フラグ, 選んだ値, 効く区分, 出社なし]
foreach ([
  ['none','none','none',false], ['none','full','full',true], ['none','half','half',false],
  ['hourly_leave','full','full',true], ['holiday_work','full','full',true],
  ['half_day_am','none','none',false], ['half_day_am','half','half',true], ['half_day_pm','full','half',true],
  ['paid_leave','full','none',false], ['legal_substitute','half','none',false], ['none','不正','none',false],
] as [$flag,$v,$eff,$no]) t("効く区分：$flag × $v", [R::effective($flag,$v), R::is_without_office($flag,$v)], [$eff,$no]);
t('効く区分をもう一度通しても同じ', R::effective('half_day_am', R::effective('half_day_am','full')), 'half');

// 保存の可否
t('通常の日は選べる', [R::change_error('none','full'),R::change_error('none','half'),R::change_error('none','none')], [null,null,null]);
t('有給の日は選べない', R::change_error('paid_leave','full'), '有給・振替休の日は、在宅を選べません。');
t('有給の日でも「なし」には戻せる', R::change_error('paid_leave','none'), null);
t('半日休の日の完全在宅は案内を出す', R::change_error('half_day_am','full'), '半日休の日は「在宅（出社なし）」を選んでください。');
t('不正な値', R::change_error('none','x'), '在宅の区分が正しくありません。');

// 日数：働いた日だけ
$d = fn($flag,$rw,$min) => ['attendance_flag'=>$flag,'remote_work'=>$rw,'rounded_actual_minutes'=>$min];
t('日数', R::counts([$d('none','full',480),$d('none','full',480),$d('none','half',480),$d('half_day_am','full',240),$d('none','full',null),$d('none','full',0),$d('paid_leave','full',480),$d('none','none',480),['attendance_flag'=>'none','rounded_actual_minutes'=>480]]), ['full'=>2,'half'=>2]);
t('日数の表示', [R::counts_label(['full'=>3,'half'=>1]),R::counts_label(['full'=>0,'half'=>2]),R::counts_label(['full'=>0,'half'=>0])], ['完全在宅 3日／半日在宅 1日','半日在宅 2日','0日']);
echo $f ? "\n$f FAILED\n" : "\nALL PASS\n"; exit($f?1:0);
