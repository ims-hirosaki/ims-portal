<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['Attendance/AttendanceFlagCalculator', 'Attendance/HolidayCalendar', 'Approval/ApprovalStateMachine', 'Approval/PaidLeaveCheck'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/$c.php"; }
use IMS\Module\Approval\PaidLeaveCheck as P;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

t('期間の日付', P::dates_between('2026-12-30', '2027-01-02'), ['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02']);
t('期間の日付：1日', P::dates_between('2026-12-24', '2026-12-24'), ['2026-12-24']);
t('期間の日付：逆順・不正・長すぎる', [P::dates_between('2026-12-25', '2026-12-24'), P::dates_between('', '2026-12-24'), P::dates_between('2026-01-01', '2027-12-31')], [[], [], []]);
t('日付の表示', [P::date_label('2026-12-20'), P::date_label('x')], ['12月20日（日）', 'x']);
t('月度の表示', [P::month_label('2026-01'), P::month_label('x')], ['2026年1月度', 'x']);

t('法定休日なしなら null', P::legal_holiday_message([]), null);
t('法定休日のメッセージ', P::legal_holiday_message(['2026-12-20', '2026-12-27']), '12月20日（日）、12月27日（日）は法定休日のため、有給休暇を使えません。法定休日を除いて、期間を分けて申請してください。');
t('提出済みの月度なしなら null', P::locked_month_message([]), null);
t('提出済みの月度のメッセージ', P::locked_month_message(['2026-12']), '2026年12月度の勤怠はすでに提出されているため、この期間の有給休暇は申請できません。先に勤怠を差し戻してもらってください。');

t('重なり：中', P::overlaps('2026-12-10', '2026-12-12', '2026-12-01', '2026-12-31'), true);
t('重なり：またぐ', P::overlaps('2026-11-30', '2026-12-01', '2026-12-01', '2026-12-31'), true);
t('重なり：端', P::overlaps('2026-12-31', '2026-12-31', '2026-12-01', '2026-12-31'), true);
t('重なり：外', P::overlaps('2027-01-01', '2027-01-02', '2026-12-01', '2026-12-31'), false);
t('重なり：不正な日付', P::overlaps('', '', '2026-12-01', '2026-12-31'), false);

$open = [
    ['id' => '5', 'status' => 'pending', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25'],
    ['id' => '6', 'status' => 'rejected', 'leave_start_date' => '2026-12-28', 'leave_end_date' => '2026-12-28'],
    ['id' => '7', 'status' => 'pending', 'leave_start_date' => '2027-01-05', 'leave_end_date' => '2027-01-05'],
    ['id' => '8', 'status' => 'pending', 'leave_start_date' => null, 'leave_end_date' => null],
];
t('承認待ちの有給：対象期間に重なるものだけ', P::pending_leave_message($open, '2026-12-01', '2026-12-31'),
  'この月度に、まだ決裁されていない有給休暇の申請があります：申請番号5（12月24日（木）〜12月25日（金）・審査中）、申請番号6（12月28日（月）・差し戻し中）。決裁が終わるか、申請を取り下げてから提出してください。');
t('承認待ちの有給：重ならなければ null', P::pending_leave_message($open, '2026-11-01', '2026-11-30'), null);
t('承認待ちの有給：終了日が無ければ開始日だけで見る', P::pending_leave_message([['id' => 9, 'status' => 'pending', 'leave_start_date' => '2026-11-30', 'leave_end_date' => null]], '2026-11-01', '2026-11-30') !== null, true);

t('別のフラグ：なし・空は除き日付順', P::flag_conflicts(['2026-12-25' => 'holiday_work', '2026-12-24' => 'none', '2026-12-23' => 'paid_leave', '2026-12-22' => '']),
  [['date' => '2026-12-23', 'flag' => 'paid_leave'], ['date' => '2026-12-25', 'flag' => 'holiday_work']]);
t('別のフラグ：なしなら null', P::flag_conflict_message([]), null);
t('別のフラグのメッセージ', P::flag_conflict_message([['date' => '2026-12-25', 'flag' => 'holiday_work']]),
  '対象日の勤怠に、すでに次の記録があります：12月25日（金） 休日出勤。このままでは勤怠に反映できないため、差し戻して勤怠を確認してもらってください。');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
