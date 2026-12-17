<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/'); $OPT = []; $UMETA = [];
function get_option($k, $d = false) { global $OPT; return array_key_exists($k, $OPT) ? $OPT[$k] : $d; }
function update_option($k, $v, $a = null) { global $OPT; $OPT[$k] = $v; return true; }
function get_user_meta($u, $k, $s = false) { global $UMETA; return $UMETA[$u][$k] ?? ''; }
function update_user_meta($u, $k, $v) { global $UMETA; $UMETA[$u][$k] = $v; return true; }
function delete_user_meta($u, $k) { global $UMETA; unset($UMETA[$u][$k]); return true; }
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HolidayCalendar.php';
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HolidaySettings.php';
use IMS\Module\Attendance\HolidayCalendar as C;
use IMS\Module\Attendance\HolidaySettings as S;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// ── 純粋関数 ──
t('曜日：2026-12-20 は日曜', C::weekday('2026-12-20'), 0);
t('曜日：2026-12-19 は土曜', C::weekday('2026-12-19'), 6);
t('曜日：不正な日付は null', [C::weekday('2026-02-30'), C::weekday('abc'), C::weekday('2026-1-1')], [null, null, null]);
t('判定：法定休日', C::kind('2026-12-20', 0, [6]), C::LEGAL);
t('判定：所定休日', C::kind('2026-12-19', 0, [6]), C::SCHEDULED);
t('判定：出勤日', C::kind('2026-12-18', 0, [6]), C::WORKDAY);
t('判定：法定休日が所定休日より優先', C::kind('2026-12-20', 0, [0, 6]), C::LEGAL);
t('判定：法定休日を設定しない', C::kind('2026-12-20', null, []), C::WORKDAY);
t('判定：不正な日付は出勤日', C::kind('xx', 0, [6]), C::WORKDAY);
t('期間内の法定休日', C::legal_dates_between('2026-12-18', '2026-12-28', 0), ['2026-12-20', '2026-12-27']);
t('期間内の法定休日：1日だけ', C::legal_dates_between('2026-12-20', '2026-12-20', 0), ['2026-12-20']);
t('期間内の法定休日：なし', C::legal_dates_between('2026-12-21', '2026-12-25', 0), []);
t('期間内の法定休日：逆順・未設定・不正', [C::legal_dates_between('2026-12-28', '2026-12-18', 0), C::legal_dates_between('2026-12-18', '2026-12-28', null), C::legal_dates_between('x', '2026-12-28', 0)], [[], [], []]);
t('期間内の法定休日：月またぎ', C::legal_dates_between('2026-12-30', '2027-01-04', 0), ['2027-01-03']);
t('曜日の正規化', [C::normalize_weekday('0'), C::normalize_weekday(6), C::normalize_weekday('7'), C::normalize_weekday(''), C::normalize_weekday('1a'), C::normalize_weekday(-1)], [0, 6, null, null, null, null]);
t('曜日一覧の正規化：重複・範囲外・法定を除き昇順', C::normalize_weekdays(['6', '0', '6', '9', 'x', 3], 0), [3, 6]);
t('曜日一覧の正規化：配列以外は空', C::normalize_weekdays('6', null), []);
t('表示', [C::weekdays_label([0, 6]), C::weekdays_label([])], ['日・土', 'なし']);

// ── 設定の読み書き ──
t('未保存：法定休日なし・所定休日なし', [S::legal_weekday(), S::company_scheduled_weekdays()], [null, []]);
S::save_company(0, [6, 0, 3]);
t('会社：法定=日、所定から日を除く', [S::legal_weekday(), S::company_scheduled_weekdays()], [0, [3, 6]]);
t('社員：未設定は会社の標準', [S::user_override(2), S::scheduled_weekdays_for(2)], [null, [3, 6]]);
S::save_user(2, [1, 2, 0]);
t('社員：個別設定（法定の日は除く）', [S::user_override(2), S::scheduled_weekdays_for(2)], [[1, 2], [1, 2]]);
S::save_user(3, []);
t('社員：個別で所定休日なし', [S::user_override(3), S::scheduled_weekdays_for(3)], [[], []]);
t('社員ごとの判定', [S::kind_for(2, '2026-12-21'), S::kind_for(2, '2026-12-19'), S::kind_for(4, '2026-12-19'), S::kind_for(3, '2026-12-20')], [C::SCHEDULED, C::WORKDAY, C::SCHEDULED, C::LEGAL]);
S::save_company(1, [6]);
t('あとから法定休日を月曜にすると、社員の個別設定の月曜は読むときに除く', S::scheduled_weekdays_for(2), [2]);
S::save_user(2, null);
t('社員：標準に戻す', [S::user_override(2), S::scheduled_weekdays_for(2)], [null, [6]]);
$OPT[S::OPTION] = 'x';
t('壊れた設定値は未設定扱い', [S::legal_weekday(), S::company_scheduled_weekdays()], [null, []]);
S::save_company(null, [0]);
t('法定休日を設定しない', [S::legal_weekday(), S::company_scheduled_weekdays()], [null, [0]]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
