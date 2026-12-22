<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['PaidLeave/LeaveUsage', 'Attendance/AttendanceFlagCalculator', 'Attendance/HolidayCalendar', 'Approval/ApprovalStateMachine', 'Approval/ApprovalTypeCatalog', 'Approval/PaidLeaveCheck'] as $c) { require IMS_SMOKE_ROOT . "/src/Module/$c.php"; }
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
    ['id' => '5', 'status' => 'pending', 'type_name' => '年休申請', 'start_date' => '2026-12-24', 'end_date' => '2026-12-25'],
    ['id' => '6', 'status' => 'rejected', 'type_name' => '残業申請', 'start_date' => '2026-12-28', 'end_date' => '2026-12-28'],
    ['id' => '7', 'status' => 'pending', 'type_name' => '年休申請', 'start_date' => '2027-01-05', 'end_date' => '2027-01-05'],
    ['id' => '8', 'status' => 'pending', 'type_name' => '遅刻・早退申請', 'start_date' => null, 'end_date' => null],
];
t('決裁前の申請：対象期間に重なるものだけ', P::pending_application_message($open, '2026-12-01', '2026-12-31'),
  'この月度に、まだ決裁されていない申請があります：申請番号5（年休申請・12月24日（木）〜12月25日（金）・審査中）、申請番号6（残業申請・12月28日（月）・差し戻し中）。決裁が終わるか、申請を取り下げてから提出してください。');
t('決裁前の申請：重ならなければ null', P::pending_application_message($open, '2026-11-01', '2026-11-30'), null);
t('決裁前の申請：終了日が無ければ開始日だけで見る', P::pending_application_message([['id' => 9, 'status' => 'pending', 'type_name' => 'x', 'start_date' => '2026-11-30', 'end_date' => null]], '2026-11-01', '2026-11-30') !== null, true);

t('別のフラグ：なし・空は除き日付順', P::flag_conflicts(['2026-12-25' => 'holiday_work', '2026-12-24' => 'none', '2026-12-23' => 'paid_leave', '2026-12-22' => '']),
  [['date' => '2026-12-23', 'flag' => 'paid_leave'], ['date' => '2026-12-25', 'flag' => 'holiday_work']]);
t('別のフラグ：なしなら null', P::flag_conflict_message([]), null);
t('別のフラグのメッセージ', P::flag_conflict_message([['date' => '2026-12-25', 'flag' => 'holiday_work']]),
  '対象日の勤怠に、すでに次の記録があります：12月25日（金） 休日出勤。');
// ── 5j-3 決裁完了の連動 ──
t('区分→勤怠フラグ', [P::target_flag('full'), P::target_flag('half_am'), P::target_flag('half_pm'), P::target_flag('hourly'), P::target_flag('x')], ['paid_leave', 'half_day_am', 'half_day_pm', 'hourly_leave', null]);
t('時間休の分', [P::hourly_minutes('hourly', '1.5'), P::hourly_minutes('hourly', '2'), P::hourly_minutes('hourly', '0'), P::hourly_minutes('hourly', 'x'), P::hourly_minutes('full', '2')], [90, 120, null, null, null]);
t('承認待ち画面の案内（画面が参照する定数）', P::REVIEW_GUIDANCE, 'このままでは決裁しても勤怠に反映できません。差し戻して、申請者に確認してもらってください。');
t('止める理由が無ければ null', P::confirm_block_message([]), null);
t('決裁を止めるメッセージ', P::confirm_block_message(['A。', 'B。']), 'この申請は勤怠に反映できないため、決裁できません。A。 B。 差し戻して、申請者に確認してもらってください。');
$snap = json_decode(P::rollback_snapshot('hourly_leave', 90, ['2026-12-25' => ['attendance_flag' => 'none', 'hourly_leave_minutes' => null], '2026-12-24' => null, '2026-12-26' => ['attendance_flag' => 'hourly_leave', 'hourly_leave_minutes' => '60']]), true);
t('元に戻す記録', $snap, ['version' => 1, 'type' => 'paid_leave', 'applied_flag' => 'hourly_leave', 'applied_minutes' => 90, 'days' => [
  ['date' => '2026-12-24', 'existed' => false, 'flag' => 'none', 'hourly_leave_minutes' => null],
  ['date' => '2026-12-25', 'existed' => true, 'flag' => 'none', 'hourly_leave_minutes' => null],
  ['date' => '2026-12-26', 'existed' => true, 'flag' => 'hourly_leave', 'hourly_leave_minutes' => 60],
]]);

// 5l-2 管理者取消の計画
$full = ['version' => 1, 'type' => 'paid_leave', 'applied_flag' => 'paid_leave', 'applied_minutes' => null, 'days' => [
  ['date' => '2027-02-10', 'existed' => false, 'flag' => 'none', 'hourly_leave_minutes' => null],
  ['date' => '2027-02-11', 'existed' => true, 'flag' => 'hourly_leave', 'hourly_leave_minutes' => 60],
]];
$row = fn(string $flag, $min = null) => ['attendance_flag' => $flag, 'hourly_leave_minutes' => $min];
t('取消：決裁のときのままなら全部戻す', P::rollback_plan($full, ['2027-02-10' => $row('paid_leave'), '2027-02-11' => $row('paid_leave')]),
  ['restore' => [['date' => '2027-02-10', 'flag' => 'none', 'minutes' => null], ['date' => '2027-02-11', 'flag' => 'hourly_leave', 'minutes' => 60]], 'conflicts' => []]);
$plan = P::rollback_plan($full, ['2027-02-10' => $row('paid_leave'), '2027-02-11' => $row('holiday_work')]);
t('取消：書き換えられた日は食い違い', [count($plan['restore']), $plan['conflicts']], [1, ['2月11日（木） 今は「' . \IMS\Module\Attendance\AttendanceFlagCalculator::label('holiday_work') . '」']]);
t('取消：行が消えていれば食い違い', count(P::rollback_plan($full, ['2027-02-10' => null, '2027-02-11' => $row('paid_leave')])['conflicts']), 1);
$hourly = ['type' => 'paid_leave', 'applied_flag' => 'hourly_leave', 'applied_minutes' => 90, 'days' => [['date' => '2027-02-16', 'existed' => true, 'flag' => 'none', 'hourly_leave_minutes' => null]]];
t('取消：時間休は分も同じなら戻す', P::rollback_plan($hourly, ['2027-02-16' => $row('hourly_leave', '90')])['conflicts'], []);
t('取消：時間休の分が変わっていれば食い違い', P::rollback_plan($hourly, ['2027-02-16' => $row('hourly_leave', '60')])['conflicts'], ['2月16日（火） 今は「' . \IMS\Module\Attendance\AttendanceFlagCalculator::label('hourly_leave') . '・60分」']);
t('取消：食い違いのメッセージ', [P::changed_after_message([]), P::changed_after_message(['a', 'b'])], [null, '決裁のあとで勤怠が書き換えられている日があります：a、b。勤怠を確認してから取り消してください。']);
t('取消：提出済みのメッセージ', [P::cancel_locked_message([]), P::cancel_locked_message(['2027-02'])], [null, '2027年2月度の勤怠はすでに提出されているため、勤怠を元に戻せません。先に勤怠を差し戻してから取り消してください。']);
t('取消：まとめ', [P::cancel_block_message([]), P::cancel_block_message(['A', 'B'])], [null, 'この申請は取り消せません。A B']);

// 月次勤務表でフラグを変えられない日（5w）
$lock9 = '申請番号12で決裁された有給休暇の日のため、ここでは変えられません。取り消すときは、人事担当者に申請の取り消しを依頼してください。';
t('ロック：期間の中の日だけ', P::flag_locks([['id' => 12, 'start_date' => '2026-11-09', 'end_date' => '2026-11-11']], '2026-11-10', '2026-11-30'),
    ['2026-11-10' => $lock9, '2026-11-11' => $lock9]);
t('ロック：終了日なしは1日', array_keys(P::flag_locks([['id' => 3, 'start_date' => '2026-11-09', 'end_date' => null]], '2026-11-01', '2026-11-30')), ['2026-11-09']);
t('ロック：重なりは先の申請', str_starts_with(P::flag_locks([['id' => 3, 'start_date' => '2026-11-09', 'end_date' => '2026-11-09'], ['id' => 4, 'start_date' => '2026-11-09', 'end_date' => '2026-11-10']], '2026-11-01', '2026-11-30')['2026-11-09'], '申請番号3で決裁'), true);
t('ロック：申請なし', P::flag_locks([], '2026-11-01', '2026-11-30'), []);
t('フラグ → 区分', [P::leave_type_for_flag('paid_leave'), P::leave_type_for_flag('half_day_am'), P::leave_type_for_flag('half_day_pm'), P::leave_type_for_flag('hourly_leave'), P::leave_type_for_flag('holiday_work')], ['full', 'half_am', 'half_pm', 'hourly', null]);
t('申請画面の初期値', P::prefill_values('half_am', '2026-12-11'), ['leave_type' => 'half_am', 'leave_start_date' => '2026-12-11', 'leave_end_date' => '2026-12-11']);
t('初期値：区分が不正なら空', P::prefill_values('xxx', '2026-12-11'), []);
t('初期値：日付が不正なら空', [P::prefill_values('full', '2026-02-30'), P::prefill_values('full', '12/11')], [[], []]);

// スタッフのフラグ変更の可否（03 §3.2・5w）
use IMS\Module\Attendance\AttendanceFlagCalculator as F;
t('有給を付ける → 申請へ', F::staff_change_error('none', 'paid_leave', null)['code'] ?? null, 'requires_application');
t('申請へのメッセージ', F::staff_change_error('none', 'half_day_am', null)['message'] ?? null, '半日休（午前）は、有給休暇申請から登録します。決裁されると、勤怠に自動で入ります。');
t('時間休・半日休（午後）も申請へ', [F::staff_change_error('none', 'hourly_leave', null)['code'] ?? null, F::staff_change_error('none', 'half_day_pm', null)['code'] ?? null], ['requires_application', 'requires_application']);
t('休日出勤・振替休は付けられる', [F::staff_change_error('none', 'holiday_work', null), F::staff_change_error('none', 'legal_substitute', null), F::staff_change_error('none', 'scheduled_substitute', null)], [null, null, null]);
t('申請を通さない有給は外せる', F::staff_change_error('paid_leave', 'none', null), null);
t('申請を通さない有給を半日休へは申請へ', F::staff_change_error('paid_leave', 'half_day_am', null)['code'] ?? null, 'requires_application');
t('決裁済みの日は外せない', F::staff_change_error('paid_leave', 'none', $lock9), ['code' => 'flag_locked', 'message' => $lock9]);
t('決裁済みの日を休日出勤にもできない', F::staff_change_error('paid_leave', 'holiday_work', $lock9)['code'] ?? null, 'flag_locked');
t('同じフラグのままなら何も言わない', [F::staff_change_error('paid_leave', 'paid_leave', $lock9), F::staff_change_error('none', 'none', null)], [null, null]);
// 5z-9 申請 → 09 の取得の形
t('申請→取得：全日は期間の毎日', P::request_usages('full', '2026-12-24', '2026-12-26', ''), [['date' => '2026-12-24', 'kind' => 'full', 'hours' => 0], ['date' => '2026-12-25', 'kind' => 'full', 'hours' => 0], ['date' => '2026-12-26', 'kind' => 'full', 'hours' => 0]]);
t('申請→取得：半日（午前・午後）', [P::request_usages('half_am', '2026-12-24', '2026-12-24', ''), P::request_usages('half_pm', '2026-12-24', '', '')], [[['date' => '2026-12-24', 'kind' => 'half', 'hours' => 0]], [['date' => '2026-12-24', 'kind' => 'half', 'hours' => 0]]]);
t('申請→取得：時間休は1時間未満を切り上げ', [P::request_usages('hourly', '2026-12-24', '2026-12-24', '1.5')[0]['hours'], P::request_usages('hourly', '2026-12-24', '2026-12-24', '2')[0]['hours']], [2, 2]);
t('申請→取得：読み取れない', [P::request_usages('hourly', '2026-12-24', '2026-12-24', ''), P::request_usages('x', '2026-12-24', '2026-12-24', ''), P::request_usages('full', 'x', 'y', '')], [[], [], []]);
// 5ab-1 有給の二重申請（A26）
$ap = static fn ($id, $st, $s, $e) => ['id' => $id, 'status' => $st, 'start_date' => $s, 'end_date' => $e];
t('重なり：申請なし', P::overlap_message([], '2026-12-24', '2026-12-25'), null);
t('重なり：前日まで・翌日からは重ならない', P::overlap_message([$ap(1, 'pending', '2026-12-22', '2026-12-23'), $ap(2, 'confirmed', '2026-12-26', '2026-12-26')], '2026-12-24', '2026-12-25'), null);
t('重なり：審査中（1日だけ）', P::overlap_message([$ap(1, 'pending', '2026-12-22', '2026-12-24')], '2026-12-24', '2026-12-25'), '同じ日の有給休暇申請がすでにあります：申請番号1（12月22日（火）〜12月24日（木）・審査中）。審査中の申請を変えるときは、その申請を取り下げてから申請し直してください。');
t('重なり：終了日なしは1日', P::overlap_message([$ap(1, 'rejected', '2026-12-24', null)], '2026-12-24', '2026-12-24'), '同じ日の有給休暇申請がすでにあります：申請番号1（12月24日（木）・差し戻し中）。差し戻し中の申請は、その申請を直して再提出するか、取り下げてください。');
$m2 = P::overlap_message([$ap(1, 'confirmed', '2026-12-24', '2026-12-24'), $ap(2, 'confirmed', '2026-12-25', '2026-12-25')], '2026-12-23', '2026-12-31');
t('重なり：複数はまとめ、案内は1回', [str_contains($m2, '申請番号1（'), str_contains($m2, '申請番号2（'), substr_count($m2, '人事担当者に取り消し')], [true, true, 1]);
t('重なり：日付が壊れた申請は無視', P::overlap_message([$ap(1, 'pending', null, null), $ap(2, 'pending', 'x', 'y')], '2026-12-24', '2026-12-24'), null);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
