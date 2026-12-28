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
  final class SalarySnapshotRepository { public static function values_for_month(int $u, string $ym): array { return ['base_salary'=>null,'allowances_json'=>'{}']; } }
  // 勤務表の日別データ（今の値）。テストの中で書き換えて「提出後に人事が直した」状態を作る
  final class AttendanceGridService {
    public static array $days = [];
    public static function month_data(int $u, string $ym): array { return ['days' => self::$days]; }
  }
}
namespace {
// 5y-9 最終承認のときに月の合計を計算し直す（実DB。修正管理表 A4）
define('ABSPATH','/'); define('ARRAY_A','ARRAY_A');
require __DIR__.'/miniwpdb.php'; $wpdb=new \MiniWpdb;
class WP_Error { public $code; public $msg; function __construct($c,$m,$d=null){$this->code=$c;$this->msg=$m;} function get_error_code(){return $this->code;} function get_error_message(){return $this->msg;} }
function is_wp_error($x){ return $x instanceof \WP_Error; }
$OPT=[]; function get_option($k,$d=false){ global $OPT; return $OPT[$k]??$d; } function update_option($k,$v,$a=null){ global $OPT; $OPT[$k]=$v; }
function current_time($f){ return '2026-12-21 10:00:00'; }
function apply_filters($n,$v,...$args){ return $v; }
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Attendance\MonthlySummaryService as M;
use IMS\Module\Attendance\MonthlySummaryRepository as R;
use IMS\Module\Attendance\MonthlySummaryCalculator as C;
use IMS\Module\Attendance\AttendanceGridService as G;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
$wpdb->query('DELETE FROM wp_monthly_summary'); $wpdb->query('DELETE FROM wp_ims_remote_allowance_rates'); $wpdb->query('DELETE FROM wp_monthly_confirmation_cancellations');
$day = fn(int $actual, int $illegal) => ['attendance_flag'=>'none','clock_in_minutes'=>540,'actual_minutes'=>$actual,'overtime_legal_min'=>0,'overtime_illegal_min'=>$illegal,'late_night_minutes'=>0];

// 提出時：12/10 は 9:00〜18:00（実労働8時間）
G::$days = ['2026-12-10' => $day(480, 0), '2026-12-11' => $day(480, 0)];
R::submit(2, '2026-12', C::aggregate(G::$days));
$wpdb->query("UPDATE wp_monthly_summary SET status='checked' WHERE user_id=2");
$row = fn() => $wpdb->get_row("SELECT * FROM wp_monthly_summary WHERE user_id=2 AND target_year_month='2026-12'", ARRAY_A);
t('提出時の合計', [(int)$row()['total_actual_minutes'], (int)$row()['total_overtime_illegal']], [960, 0]);

// 提出後に人事が 12/10 の退勤を 18:00 → 20:00 に直した（日別は2時間増え、法定外残業2時間）
G::$days['2026-12-10'] = $day(600, 120);
t('直しただけでは合計は提出時のまま', (int)$row()['total_actual_minutes'], 960);

// 最終承認で、その時点の日別から計算し直して保存する
$r = M::final_approve(1, 2, '2026-12');
t('最終承認できる', is_wp_error($r) ? $r->get_error_code() : 'ok', 'ok');
t('状態は確定', $row()['status'], 'confirmed');
t('総労働は直した後の値', (int)$row()['total_actual_minutes'], 1080);
t('法定外残業も直した後の値', (int)$row()['total_overtime_illegal'], 120);
t('出勤日数も計算し直す', (int)$row()['total_work_days'], 2);
t('計算は提出時と同じ aggregate()', (int)$row()['total_actual_minutes'], C::aggregate(G::$days)['total_actual_minutes']);

// 確定を取り消して最終承認し直したときも、その時点で計算し直す
\IMS\Module\Attendance\ConfirmationCancelSettings::update(true);
M::cancel_confirmation(1, 2, '2026-12', 'checked', '直す');
G::$days['2026-12-11'] = $day(420, 0);
M::final_approve(1, 2, '2026-12');
t('最終承認し直すと、その時点の値', (int)$row()['total_actual_minutes'], 1020);

// 差し戻し（最終差し戻し）では合計を書き換えない
$wpdb->query("UPDATE wp_monthly_summary SET status='checked', total_actual_minutes=1 WHERE user_id=2");
M::final_reject(1, 2, '2026-12', '確認して');
t('差し戻しでは合計を書き換えない', (int)$row()['total_actual_minutes'], 1);

// 5ac-4 在宅ワーク手当：最終承認で日数・日額・金額を固定する
use IMS\Module\Attendance\RemoteAllowanceRepository as RA;
$snap = fn() => $row()['snapshot_remote_allowance'];
$wpdb->query("UPDATE wp_monthly_summary SET status='checked' WHERE user_id=2");
G::$days = ['2026-12-10'=>$day(480,0)+['remote_work'=>'full','rounded_actual_minutes'=>480], '2026-12-11'=>$day(480,0)+['remote_work'=>'half','rounded_actual_minutes'=>480]];
$r = M::final_approve(1, 2, '2026-12');
t('日額が未設定なら承認を止める', [is_wp_error($r) ? $r->get_error_code() : 'ok', $row()['status']], ['remote_allowance_unset','checked']);
RA::add(250, 100, '2026-12', 1); RA::add(999, 999, '2027-01', 1);
t('日額を登録すれば承認できる', M::final_approve(1, 2, '2026-12'), true);
t('日数・日額・金額を記録', json_decode($snap(), true), ['full_days'=>1,'half_days'=>1,'full_rate'=>250,'half_rate'=>100,'amount'=>350]);
RA::add(500, 500, '2026-12', 1);
t('確定後に日額を変えても記録は変わらない', json_decode($snap(), true)['amount'], 350);
M::cancel_confirmation(1, 2, '2026-12', 'checked', '日額の修正');
t('確定の取り消しで空に戻る', $snap(), null);
t('取り消し前の値は取り消し記録に残る', json_decode((string) $wpdb->get_var("SELECT prev_snapshot_remote_allowance FROM wp_monthly_confirmation_cancellations ORDER BY id DESC LIMIT 1"), true)['amount'], 350);
M::final_approve(1, 2, '2026-12');
t('承認し直すと新しい日額', json_decode($snap(), true)['amount'], 1000);
echo $f?"FAILED $f\n":"ALL PASS\n"; exit($f?1:0);
}
