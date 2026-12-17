<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5n 残業申請の予定終了と実際の退勤打刻のずれ（OvertimeDivergenceCalculator）：日をまたぐ予定・最後の退勤・ずれの分と表示・しきい値
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Approval/OvertimeDivergenceCalculator.php';
use IMS\Module\Approval\OvertimeDivergenceCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

t('予定終了：同じ日', C::planned_end('2027-01-15', '17:00', '18:00'), '2027-01-15 18:00:00');
t('予定終了：日をまたぐ（終了が開始より前）', C::planned_end('2027-01-31', '22:00', '01:30'), '2027-02-01 01:30:00');
t('予定終了：秒つきの時刻も読む', C::planned_end('2027-01-15', '17:00:00', '18:00:00'), '2027-01-15 18:00:00');
t('予定終了：読めない', [C::planned_end('2027-02-30', '17:00', '18:00'), C::planned_end('2027-01-15', '', '18:00'), C::planned_end('2027-01-15', '17:00', '25:00')], [null, null, null]);

$logs = [
  ['punch_type' => 'clock_in', 'punched_at' => '2027-01-15 08:58:00'],
  ['punch_type' => 'clock_out', 'punched_at' => '2027-01-15 12:00:00'],
  ['punch_type' => 'clock_in', 'punched_at' => '2027-01-15 13:00:00'],
  ['punch_type' => 'clock_out', 'punched_at' => '2027-01-15 19:32:40'],
];
t('最後の退勤打刻', C::last_clock_out($logs), '2027-01-15 19:32:40');
t('退勤が無い', C::last_clock_out([['punch_type' => 'clock_in', 'punched_at' => '2027-01-15 08:58:00']]), null);

t('ずれ：遅く帰った（秒は切り捨て）', C::diff_minutes('2027-01-15 18:00:00', '2027-01-15 19:32:40'), 92);
t('ずれ：早く帰った', C::diff_minutes('2027-01-15 18:00:00', '2027-01-15 17:34:59'), -25);
t('ずれ：日をまたいだ退勤', C::diff_minutes('2027-01-15 23:00:00', '2027-01-16 00:10:00'), 70);
t('ずれ：読めない', C::diff_minutes('2027-01-15 18:00:00', 'x'), null);

t('しきい値：ちょうどは「ずれあり」', [C::is_divergent(30, 30), C::is_divergent(29, 30), C::is_divergent(-30, 30), C::is_divergent(-29, 30), C::is_divergent(null, 30)], [true, false, true, false, false]);
t('しきい値：壊れた値は既定の30分', [C::normalize_threshold(0), C::normalize_threshold(-5), C::normalize_threshold(45)], [30, 30, 45]);

t('ずれの表示', [C::diff_label(92), C::diff_label(-25), C::diff_label(0), C::diff_label(60), C::diff_label(-125)], ['＋1時間32分', '−25分', '±0分', '＋1時間', '−2時間5分']);
t('時刻の表示', [C::time_label('2027-01-15', '2027-01-15 09:05:00'), C::time_label('2027-01-15', '2027-01-16 01:30:00'), C::time_label('2027-01-15', '2027-01-14 23:00:00'), C::time_label('2027-01-15', '2027-01-18 10:00:00')], ['9:05', '翌日 1:30', '前日 23:00', '1月18日 10:00']);

$in = ['target_date' => '2027-01-15', 'overtime_start_time' => '17:00', 'overtime_end_time' => '18:00', 'reason' => 'x'];
t('比べる：ずれあり', C::compare($in, '2027-01-15 19:32:00', 30), ['date' => '2027-01-15', 'planned_end' => '2027-01-15 18:00:00', 'clock_out' => '2027-01-15 19:32:00', 'diff' => 92, 'divergent' => true]);
t('比べる：しきい値未満', C::compare($in, '2027-01-15 18:20:00', 30)['divergent'], false);
t('比べる：退勤がまだ', C::compare($in, null, 30), ['date' => '2027-01-15', 'planned_end' => '2027-01-15 18:00:00', 'clock_out' => null, 'diff' => null, 'divergent' => false]);
t('比べる：入力が読めない', C::compare(['target_date' => '2027-01-15'], '2027-01-15 19:00:00', 30), null);
// 5n-2 アラート
$a = ['planned_end' => '2027-01-15 18:00:00'];
t('予定終了のいちばん遅いものを選ぶ', C::pick_latest([3 => $a, 5 => ['planned_end' => '2027-01-15 20:00:00'], 7 => ['planned_end' => '2027-01-15 19:00:00']])[0], 5);
t('同じ時刻なら申請番号の大きいほう', C::pick_latest([8 => $a, 4 => $a])[0], 8);
t('無ければ null', C::pick_latest([]), null);
$cmp = C::compare($in, '2027-01-15 19:32:00', 30);
$rec = C::alert_record($cmp, 30, C::NOTIFIED_SENT, '2027-01-15 19:32:05');
t('アラートの記録', json_decode($rec, true), ['version' => 1, 'planned_end' => '2027-01-15 18:00:00', 'clock_out' => '2027-01-15 19:32:00', 'diff' => 92, 'threshold' => 30, 'notified' => 'sent', 'recorded_at' => '2027-01-15 19:32:05']);
$e = C::alert_log_entries([$rec, 'こわれた', C::alert_record(C::compare($in, '2027-01-16 00:10:00', 30), 30, C::NOTIFIED_NO_ROOM, '2027-01-16 00:10:01'), C::alert_record($cmp, 30, C::NOTIFIED_RETRYING, '2027-01-15 19:40:00')], '2027-01-15');
t('承認ログに出す行（読めない記録は飛ばす）', count($e), 3);
t('承認ログの行の形', $e[0], ['step_order' => 0, 'approver_id' => 0, 'action' => 'divergence_alert', 'comment' => '予定終了 18:00 → 実際の退勤 19:32（＋1時間32分）。チャットでお知らせしました。', 'acted_at' => '2027-01-15 19:32:05', 'label' => '退勤打刻とのずれを検知']);
t('通知先が無い・送り直し中', [$e[1]['comment'], $e[2]['comment']], ['予定終了 18:00 → 実際の退勤 翌日 0:10（＋6時間10分）。通知先のチャットルームが未設定のため、お知らせは送っていません。', '予定終了 18:00 → 実際の退勤 19:32（＋1時間32分）。チャットへの送信に失敗したため、自動で送り直しています。']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
