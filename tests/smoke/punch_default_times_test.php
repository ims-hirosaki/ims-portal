<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Timecard/StatusCalculator.php';
require IMS_SMOKE_ROOT . '/src/Module/Timecard/PunchDatetimeRange.php';
require IMS_SMOKE_ROOT . '/src/Module/Timecard/PunchDefaultTimes.php';
use IMS\Module\Timecard\PunchDefaultTimes as D;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$v = fn(string $in, string $bin, string $bout, string $out) => ['clock_in' => $in, 'break_in' => $bin, 'break_out' => $bout, 'clock_out' => $out];
$order = ['時刻の順番が合いません。出勤 → 休憩開始 → 休憩終了 → 退勤 の順にしてください。'];

$day = $v('08:30', '12:00', '12:45', '17:15');
t('日勤はエラーなし', D::errors($day), []);
t('日勤はすべて当日', array_column(D::resolve($day), 'next_day'), [false, false, false, false]);
t('日勤の時刻', array_column(D::resolve($day), 'time'), ['08:30', '12:00', '12:45', '17:15']);

$night = $v('22:00', '02:00', '03:00', '07:00');
t('夜勤はエラーなし', D::errors($night), []);
t('夜勤は出勤より早い時刻が翌日', array_column(D::resolve($night), 'next_day'), [false, true, true, true]);
t('翌日 12:00 ちょうどまで', D::errors($v('22:00', '', '', '12:00')), []);
t('翌日 12:01 はエラー', count(D::errors($v('22:00', '', '', '12:01'))), 1);
t('日付の境界が 14 時なら翌日 13:00 も可', D::errors($v('22:00', '', '', '13:00'), 14), []);

t('すべて空（設定を消す）', D::errors($v('', '', '', '')), []);
t('すべて空なら初期値なし', D::resolve($v('', '', '', '')), []);
t('退勤だけの設定は当日', D::resolve($v('', '', '', '07:00')), ['clock_out' => ['time' => '07:00', 'next_day' => false]]);
t('未保存なら全員共通の初期値', D::from_saved(''), $day);
t('全員共通の初期値はエラーなし', D::errors(D::INITIAL), []);
t('保存済みなら本人の設定', D::from_saved($night), $night);
t('空欄で保存したら空欄のまま', D::from_saved($v('', '', '', '')), $v('', '', '', ''));

t('休憩の開始と終了が逆', D::errors($v('08:30', '12:45', '12:00', '17:15')), $order);
t('休憩が退勤より後', D::errors($v('08:30', '18:00', '', '17:15')), $order);
t('出勤と退勤が同じ', D::errors($v('08:30', '', '', '08:30')), $order);
t('出勤なしでも順番を見る', D::errors($v('', '12:45', '12:00', '')), $order);

t('ない時刻', D::errors($v('25:00', '', '', '')), ['出勤の時刻を正しく入力してください。']);
t('配列が来たとき', D::errors(['clock_in' => ['08:30']]), ['出勤の時刻を正しく入力してください。']);
t('壊れた保存値は空', D::normalize(['clock_in' => "08:30\n<b>", 'break_in' => 5, 'other' => '09:00']), $v('', '', '', ''));

echo $f === 0 ? "ALL PASS\n" : "$f FAILED\n";
exit($f === 0 ? 0 : 1);
