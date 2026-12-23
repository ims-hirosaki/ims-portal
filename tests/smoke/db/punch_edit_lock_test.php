<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
// 5ab-13 打刻の修正・追加・取り消しを1人ずつ順番に処理する（実DB・2プロセス。修正管理表 A39）
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
require __DIR__ . '/miniwpdb.php';
class AddPunchTestWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d, $f = null) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new AddPunchTestWpdb;
spl_autoload_register(function ($c) { if (str_starts_with($c, 'IMS\\')) { $p = IMS_SMOKE_ROOT . '/src/' . str_replace('\\', '/', substr($c, 4)) . '.php'; if (is_readable($p)) require $p; } });

// WordPress の代わり
$GLOBALS['caps'] = ['ims_use_portal' => true, 'ims_manage_users' => true, 'ims_correct_own_punch' => true];
$GLOBALS['users'] = [9921 => ['ims_use_portal'], 9922 => ['ims_use_portal'], 9923 => []];
$GLOBALS['opt'] = ['ims_timecard_settings' => ['staff_correction_level' => 'pre_closing']];
function is_user_logged_in() { return true; }
function current_user_can($cap) { return !empty($GLOBALS['caps'][$cap]); }
function get_current_user_id() { return 9921; }
function get_userdata($id) { return isset($GLOBALS['users'][$id]) ? (object) ['ID' => $id] : false; }
function user_can($u, $cap) { return in_array($cap, $GLOBALS['users'][is_object($u) ? $u->ID : $u] ?? [], true); }
function get_option($k, $d = false) { return $GLOBALS['opt'][$k] ?? $d; }
function current_time($f) { $t = strtotime('2026-12-18 10:00:00'); return $f === 'timestamp' ? $t : date($f === 'mysql' ? 'Y-m-d H:i:s' : $f, $t); }
function wp_timezone() { return new DateTimeZone('UTC'); }
// フックはロックを解放してから出る（別の接続から取れるかで確かめる）
function do_action($h, ...$a) { $GLOBALS['fired'][] = [$h, isset($GLOBALS['other']) ? $GLOBALS['other']->get_var("SELECT IS_FREE_LOCK('{$GLOBALS['lock']}')") : null]; }
function apply_filters($h, $v, ...$a) { return $v; }

use IMS\Module\Timecard\PunchService as P;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$A = 9921; $T = 9922;
$lock = (new ReflectionMethod(IMS\Module\Timecard\Repository::class, 'lock_name'))->invoke(null, $T);

// 子プロセス：親がロックを持っている間に始まり、順番を待ってから処理する
if (($argv[1] ?? '') === 'child') {
  $r = match ($argv[2]) {
    'add'     => P::add_punch_for_employee($A, $T, '2026-12-17', $argv[3], $argv[4], '同時'),
    'correct' => P::correct_punch($A, (int) $argv[3], $argv[4], '同時'),
    'void'    => P::void_punch($A, (int) $argv[3], '同時'),
  };
  echo $r['ok'] ? 'ok' : $r['code']; exit;
}
$clean = function () use ($wpdb, $T) {
  $wpdb->query("DELETE c FROM wp_attendance_corrections c JOIN wp_attendance_logs l ON l.log_id = c.log_id WHERE l.user_id = $T");
  $wpdb->query("DELETE FROM wp_attendance_logs WHERE user_id = $T");
};
$other = new MiniWpdb; // 別の人の操作の代わり（別の接続）
$hold = fn() => $other->get_var("SELECT GET_LOCK('$lock', 1)"); $free = fn() => $other->get_var("SELECT RELEASE_LOCK('$lock')");
$both = function (array $x, array $y) use ($hold, $free) { // 2つを、どちらも順番待ちにしてから同時に進める
  $hold(); $ps = [];
  foreach ([$x, $y] as $args) { $p = proc_open(array_merge([PHP_BINARY, __FILE__, 'child'], array_map('strval', $args)), [1 => ['pipe', 'w'], 2 => STDERR], $pipes); $ps[] = [$p, $pipes[1]]; }
  usleep(700000); $free(); $out = [];
  foreach ($ps as [$p, $io]) { $out[] = stream_get_contents($io); proc_close($p); }
  sort($out); return $out;
};
$count = fn(string $type) => (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_attendance_logs WHERE user_id = $T AND punch_type = '$type' AND voided_at IS NULL");
$clean();

t('出勤の追加が2つ同時：1つだけ入る', [$both(['add', 'clock_in', '2026-12-17 09:00:00'], ['add', 'clock_in', '2026-12-17 09:01:00']), $count('clock_in')], [['duplicate', 'ok'], 1]);
t('休憩開始の追加が2つ同時：1つだけ入る', [$both(['add', 'break_in', '2026-12-17 12:00:00'], ['add', 'break_in', '2026-12-17 12:00:00']), $count('break_in')], [['inconsistent', 'ok'], 1]);
$b = (int) $wpdb->get_var("SELECT log_id FROM wp_attendance_logs WHERE user_id = $T AND punch_type = 'break_in'");
t('取り消しが2つ同時：1つは取り消し済みと案内', $both(['void', $b], ['void', $b]), ['already_voided', 'ok']);
$in = (int) $wpdb->get_var("SELECT log_id FROM wp_attendance_logs WHERE user_id = $T AND punch_type = 'clock_in'");
t('出勤の10時への修正と、9時30分の退勤の追加が同時：片方だけ通る', $both(['correct', $in, '2026-12-17 10:00:00'], ['add', 'clock_out', '2026-12-17 09:30:00']), ['inconsistent', 'ok']);

// 順番が来ないとき
$before = $wpdb->get_results("SELECT * FROM wp_attendance_logs WHERE user_id = $T");
$hold();
t('順番が来なければ、修正・追加・取り消しとも断る', [P::correct_punch($A, $in, '2026-12-17 08:00:00', 'x')['code'], P::add_punch_for_employee($A, $T, '2026-12-16', 'clock_in', '2026-12-16 09:00:00', 'x')['code'], P::void_punch($A, $in, 'x')['code']], ['duplicate', 'duplicate', 'duplicate']);
t('何も変わらない', $wpdb->get_results("SELECT * FROM wp_attendance_logs WHERE user_id = $T"), $before);
$free();

// フックはロックを解放してから1回ずつ。断ったときは出さず、ロックも残さない
$clean(); $fired = [];
$id = P::add_punch_for_employee($A, $T, '2026-12-17', 'clock_in', '2026-12-17 09:00:00', 'x')['log_id'];
P::correct_punch($A, $id, '2026-12-17 08:30:00', 'x'); P::void_punch($A, $id, 'x');
t('受け口はロックを解放した後に出る', $fired, [['ims_timecard_punch_added', '1'], ['ims_timecard_punch_corrected', '1'], ['ims_timecard_punch_voided', '1']]);
t('取り消し済みは断る・受け口は出ない・ロックは残らない', [P::void_punch($A, $id, 'x')['code'], count($fired), $other->get_var("SELECT IS_FREE_LOCK('$lock')")], ['already_voided', 3, '1']);
$GLOBALS['caps']['ims_manage_users'] = false;
t('権限の無い他人の打刻は、順番待ちもせず見つからない扱い', [P::correct_punch(9923, $id, '2026-12-17 08:30:00', 'x')['code'], P::void_punch(9923, $id, 'x')['code']], ['not_found', 'not_found']);

$clean();
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
