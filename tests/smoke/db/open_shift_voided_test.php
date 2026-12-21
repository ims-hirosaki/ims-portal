<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
// 5y-13 日をまたぐ勤務の判定で、取り消した打刻を数えない（実DB。修正管理表 A19）
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new MiniWpdb;
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Timecard\Repository as R;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
$U = 9901;
$wpdb->query("DELETE FROM wp_attendance_logs WHERE user_id = $U");
$add = function (string $type, string $at, ?string $voided = null) use ($wpdb, $U) {
    $wpdb->insert('wp_attendance_logs', ['user_id'=>$U,'work_date'=>'2026-12-17','punch_type'=>$type,'punched_at'=>$at,'voided_at'=>$voided]);
};

// 12/17 22:00 出勤 → 12/18 1:00 に誤って退勤 → 取り消し
$add('clock_in', '2026-12-17 22:00:00');
$add('clock_out', '2026-12-18 01:00:00', '2026-12-18 01:05:00');
$open = R::open_shift($U, '2026-12-18');
t('取り消した退勤では勤務が閉じない', $open['work_date'] ?? null, '2026-12-17');
t('出勤時刻はそのまま', $open['clock_in_at'] ?? null, '2026-12-17 22:00:00');

// 本物の退勤を押したら閉じる
$add('clock_out', '2026-12-18 06:00:00');
t('有効な退勤があれば閉じる', R::open_shift($U, '2026-12-18'), null);

// 出勤そのものを取り消した日は、開いている勤務にならない
$wpdb->query("DELETE FROM wp_attendance_logs WHERE user_id = $U");
$add('clock_in', '2026-12-17 22:00:00', '2026-12-17 22:10:00');
t('取り消した出勤だけの日は開いていない', R::open_shift($U, '2026-12-18'), null);

$wpdb->query("DELETE FROM wp_attendance_logs WHERE user_id = $U");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
