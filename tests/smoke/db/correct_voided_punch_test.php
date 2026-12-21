<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
// 5y-14 取り消した打刻は修正できない（実DB。修正管理表 A38）
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new MiniWpdb;
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Timecard\PunchService as P;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
$U = 9902;
$wpdb->query("DELETE FROM wp_attendance_logs WHERE user_id = $U");
$wpdb->insert('wp_attendance_logs', ['user_id'=>$U,'work_date'=>'2026-12-17','punch_type'=>'clock_out','punched_at'=>'2026-12-17 18:00:00','voided_at'=>'2026-12-17 18:10:00']);
$id = (int) $wpdb->get_var("SELECT MAX(log_id) FROM wp_attendance_logs WHERE user_id = $U");

$r = P::correct_punch($U, $id, '2026-12-17 19:00:00', '検証');
t('取り消した打刻の修正は断る', $r['code'], 'already_voided');
t('文言', $r['message'], 'この打刻は取り消し済みのため修正できません。');
$at = $wpdb->get_var("SELECT punched_at FROM wp_attendance_logs WHERE log_id = $id");
t('打刻の時刻は変わらない', $at, '2026-12-17 18:00:00');

$wpdb->query("DELETE FROM wp_attendance_logs WHERE user_id = $U");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
