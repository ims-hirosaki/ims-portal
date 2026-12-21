<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
// 5y-34 人事・管理者が社員を指定して打刻を追加する（実DB。PunchService::add_punch_for_employee。修正管理表 A24）
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
require __DIR__ . '/miniwpdb.php';
class AddPunchTestWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d, $f = null) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new AddPunchTestWpdb;
spl_autoload_register(function ($c) { if (str_starts_with($c, 'IMS\\')) { $p = IMS_SMOKE_ROOT . '/src/' . str_replace('\\', '/', substr($c, 4)) . '.php'; if (is_readable($p)) require $p; } });

// WordPress の代わり
$GLOBALS['caps'] = ['ims_use_portal' => true, 'ims_manage_users' => true, 'ims_correct_own_punch' => true];
$GLOBALS['users'] = [9911 => ['ims_use_portal'], 9912 => ['ims_use_portal'], 9913 => []]; // 9913：ポータルを使わない人
$GLOBALS['opt'] = ['ims_timecard_settings' => ['staff_correction_level' => 'disabled']];
function is_user_logged_in() { return true; }
function current_user_can($cap) { return !empty($GLOBALS['caps'][$cap]); }
function get_current_user_id() { return 9911; }
function get_userdata($id) { return isset($GLOBALS['users'][$id]) ? (object) ['ID' => $id] : false; }
function user_can($u, $cap) { return in_array($cap, $GLOBALS['users'][is_object($u) ? $u->ID : $u] ?? [], true); }
function get_option($k, $d = false) { return $GLOBALS['opt'][$k] ?? $d; }
function current_time($f) { $t = strtotime('2026-12-18 10:00:00'); return $f === 'timestamp' ? $t : date($f === 'mysql' ? 'Y-m-d H:i:s' : $f, $t); }
function wp_timezone() { return new DateTimeZone('UTC'); }
function do_action($h, ...$a) { $GLOBALS['fired'][] = [$h, ...$a]; }
function apply_filters($h, $v, ...$a) { return $v; }

use IMS\Module\Timecard\PunchService as P;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$T = 9912; $A = 9911;
$clean = function () use ($wpdb, $T) {
  $wpdb->query("DELETE c FROM wp_attendance_corrections c JOIN wp_attendance_logs l ON l.log_id = c.log_id WHERE l.user_id = $T");
  $wpdb->query("DELETE FROM wp_attendance_logs WHERE user_id = $T");
};
$clean();

// 修正の許可が「禁止」でも、人事・管理者は社員の昨日の出勤を追加できる
$GLOBALS['fired'] = [];
$r = P::add_punch_for_employee($A, $T, '2026-12-17', 'clock_in', '2026-12-17 09:00:00', '出勤の押し忘れ（本人から申し出）');
t('追加できる', [$r['ok'], $r['message'], $r['work_date'], $r['punch_type']], [true, '打刻を追加しました。', '2026-12-17', 'clock_in']);
$row = $wpdb->get_row("SELECT user_id, work_date, punch_type, punched_at, is_auto_filled FROM wp_attendance_logs WHERE log_id = " . (int) $r['log_id'], ARRAY_A);
t('打刻は社員のものとして入る', $row, ['user_id' => (string) $T, 'work_date' => '2026-12-17', 'punch_type' => 'clock_in', 'punched_at' => '2026-12-17 09:00:00', 'is_auto_filled' => '0']);
$corr = $wpdb->get_row("SELECT original_datetime, corrected_datetime, reason, corrected_by FROM wp_attendance_corrections WHERE log_id = " . (int) $r['log_id'], ARRAY_A);
t('修正履歴：追加・理由・操作した人', $corr, ['original_datetime' => null, 'corrected_datetime' => '2026-12-17 09:00:00', 'reason' => '出勤の押し忘れ（本人から申し出）', 'corrected_by' => (string) $A]);
t('勤怠の再計算の受け口は社員に向けて出る', $GLOBALS['fired'][0], ['ims_timecard_punch_added', $T, '2026-12-17', '2026-12-17 09:00:00', (int) $r['log_id']]);

// 退勤（夜勤明けの翌日の日時）も追加できる
t('翌日 9:05 の退勤も追加できる', P::add_punch_for_employee($A, $T, '2026-12-17', 'clock_out', '2026-12-18 09:05:00', '退勤の押し忘れ')['ok'], true);

// 同じ規則で断る
t('出勤が既にあれば修正を案内', P::add_punch_for_employee($A, $T, '2026-12-17', 'clock_in', '2026-12-17 08:00:00', 'x')['code'], 'duplicate');
t('理由が空は不可', P::add_punch_for_employee($A, $T, '2026-12-16', 'clock_in', '2026-12-16 09:00:00', '  ')['code'], 'reason_required');
t('範囲外（翌日12時より後）は不可', P::add_punch_for_employee($A, $T, '2026-12-16', 'clock_in', '2026-12-17 13:00:00', 'x')['code'], 'datetime_out_of_range');
t('今より先は不可', P::add_punch_for_employee($A, $T, '2026-12-18', 'clock_out', '2026-12-18 18:00:00', 'x')['code'], 'datetime_out_of_range');

// 対象の社員
t('いない社員は不可', P::add_punch_for_employee($A, 99999, '2026-12-16', 'clock_in', '2026-12-16 09:00:00', 'x')['code'], 'not_found');
t('ポータルを使わない人は不可', P::add_punch_for_employee($A, 9913, '2026-12-16', 'clock_in', '2026-12-16 09:00:00', 'x')['code'], 'not_found');

// 権限：人事管理担当者未満は使えない
$GLOBALS['caps']['ims_manage_users'] = false;
$r = P::add_punch_for_employee($A, $T, '2026-12-16', 'clock_in', '2026-12-16 09:00:00', 'x');
t('人事未満は使えない', [$r['code'], $r['message']], ['correction_not_allowed', '社員の打刻を追加できるのは、人事管理担当者・システム管理者だけです。']);
$GLOBALS['caps']['ims_manage_users'] = true;

// スタッフ本人の追加はこれまでどおり（修正の許可が「禁止」なら追加できない・本人の打刻として入る）
$GLOBALS['caps']['ims_manage_users'] = false;
t('本人の追加：禁止の設定なら不可（変わらない）', P::add_missing_punch($T, '2026-12-16', 'clock_in', '2026-12-16 09:00:00', 'x')['code'], 'correction_not_allowed');
$GLOBALS['opt']['ims_timecard_settings']['staff_correction_level'] = 'pre_closing';
$r = P::add_missing_punch($T, '2026-12-16', 'clock_in', '2026-12-16 09:00:00', '本人');
t('本人の追加：許可されていれば追加・修正者は本人', [$r['ok'], $wpdb->get_var("SELECT corrected_by FROM wp_attendance_corrections WHERE log_id = " . (int) $r['log_id'])], [true, (string) $T]);
$GLOBALS['caps']['ims_manage_users'] = true;

$clean();
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
