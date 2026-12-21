<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5s-1 テスト用の勤怠CSV取り込みの判定（PunchCsvCalculator）
define('ABSPATH', '/');
require dirname(__DIR__, 2) . '/src/Module/Timecard/PunchCsvCalculator.php';
use IMS\Module\Timecard\PunchCsvCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$today = '2026-12-18';
$times = static fn (array $r): array => array_map(static fn ($p) => $p['punch_type'] . ' ' . $p['punched_at'], $r['punches']);

$r = C::evaluate_row('T001', '2026/11/4', '9:00', '18:00', '12:00', '13:00', $today);
t('通常の1日', $times($r), ['clock_in 2026-11-04 09:00:00', 'break_in 2026-11-04 12:00:00', 'break_out 2026-11-04 13:00:00', 'clock_out 2026-11-04 18:00:00']);
t('日付をそろえる', $r['work_date'], '2026-11-04');

$r = C::evaluate_row('T001', '2026-11-04', '08:30:00', '17:15', '', '', $today);
t('休憩なし・秒付き', $times($r), ['clock_in 2026-11-04 08:30:00', 'clock_out 2026-11-04 17:15:00']);

$r = C::evaluate_row('T001', '2026-11-30', '22:00', '6:00', '2:00', '3:00', $today);
t('夜勤は翌日の退勤（月末またぎ）', $times($r), ['clock_in 2026-11-30 22:00:00', 'break_in 2026-12-01 02:00:00', 'break_out 2026-12-01 03:00:00', 'clock_out 2026-12-01 06:00:00']);
t('夜勤の勤務日は出勤の日', $r['work_date'], '2026-11-30');

$r = C::evaluate_row('T001', '2026-11-04', '9:00', '18:00', '13:00', '12:00', $today);
t('休憩の順番が逆はエラー', count($r['messages']), 1);
$r = C::evaluate_row('T001', '2026-11-04', '9:00', '18:00', '17:00', '19:00', $today);
t('休憩が退勤より後はエラー', count($r['messages']), 1);
$r = C::evaluate_row('T001', '2026-11-04', '9:00', '18:00', '12:00', '', $today);
t('休憩の片方だけはエラー', $r['messages'], ['休憩は開始と終了の両方を書くか、両方を空にしてください。']);
$r = C::evaluate_row('', '2026-12-18', '25:00', '', '', '', $today);
t('空・今日・読めない時刻をまとめて出す', count($r['messages']), 4);
t('今日はだめ', C::evaluate_row('T1', '2026-12-18', '9:00', '10:00', '', '', $today)['messages'], ['今日より前の日付だけ取り込めます。']);
t('存在しない日付', C::normalize_date('2026-02-30'), null);
t('前日はよい', C::evaluate_row('T1', '2026-12-17', '9:00', '10:00', '', '', $today)['messages'], []);

$rows = [
    ["\xEF\xBB\xBF社員番号", '日付', '出勤', '退勤', '休憩開始', '休憩終了'],
    ['T001', '2026-11-04', '9:00', '18:00', '12:00', '13:00'],
    ['T001', '2026/11/04', '9:00', '18:00'],
    ['T002', '2026-11-04', '9:00', 'x'],
];
$e = C::evaluate($rows, $today);
t('ヘッダ行（BOM付き）を飛ばす', count($e['valid']), 1);
t('有効行の行番号', $e['valid'][0]['line'], 2);
t('同じ社員・日付の2行目はエラー', $e['errors'][0]['line'], 3);
t('読めない退勤はエラー', $e['errors'][1]['code'], 'T002');
t('データなし', C::evaluate([C::COLUMN_LABELS], $today)['fatal'] !== null, true);
t('上限超え', C::evaluate(array_fill(0, C::MAX_ROWS + 1, ['T1']), $today)['fatal'] !== null, true);
// A43：昨日の夜勤を朝に取り込むと、退勤が今より後になる
$r = C::evaluate_row('T1', '2026-12-20', '22:00', '12:00', '', '', '2026-12-21', '2026-12-21 09:00:00');
t('退勤が今より後ならエラー', $r['messages'], ['退勤（12/21 12:00）がまだ来ていない時刻です。退勤の時刻を過ぎてから取り込んでください。']);
t('そのときは何も取り込まない', $r['punches'], []);
$r = C::evaluate_row('T1', '2026-12-20', '22:00', '07:00', '', '', '2026-12-21', '2026-12-21 09:00:00');
t('退勤が今より前なら取り込める', $r['messages'], []);
t('退勤は翌日 7:00', $r['punches'][1]['punched_at'], '2026-12-21 07:00:00');
$r = C::evaluate_row('T1', '2026-12-20', '22:00', '12:00', '', '', '2026-12-21');
t('今を渡さなければ従来どおり', $r['messages'], []);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
