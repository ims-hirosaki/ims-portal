<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['DateMath', 'GrantRepository', 'LeaveUsage', 'BalanceCalculator', 'FiveDayObligationCalculator', 'HourlyAllowanceCalculator', 'EmployeeLeaveStatus', 'LedgerCsvBuilder'] as $c) {
    require IMS_SMOKE_ROOT . '/src/Module/PaidLeave/' . $c . '.php';
}
use IMS\Module\PaidLeave\EmployeeLeaveStatus as S;
use IMS\Module\PaidLeave\LedgerCsvBuilder as L;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// 2026-04-01 に入社日基準で 10日（法定）、移行時の残日数 3日と2時間、取り消した付与 5日
$grants = [
    ['id' => 1, 'grant_type' => 'opening', 'grant_date' => '2025-04-01', 'expires_on' => '2027-03-31', 'granted_days' => '3.0', 'granted_hours' => '2', 'service_months' => null, 'is_proportional' => '0', 'voided_at' => null, 'void_reason' => null, 'note' => ''],
    ['id' => 2, 'grant_type' => 'statutory', 'grant_date' => '2026-04-01', 'expires_on' => '2028-03-31', 'granted_days' => '10.0', 'granted_hours' => '0', 'service_months' => '6', 'is_proportional' => '0', 'voided_at' => null, 'void_reason' => null, 'note' => ''],
    ['id' => 3, 'grant_type' => 'extra', 'grant_date' => '2026-05-01', 'expires_on' => '2028-04-30', 'granted_days' => '5.0', 'granted_hours' => '0', 'service_months' => null, 'is_proportional' => '0', 'voided_at' => '2026-05-02 10:00:00', 'void_reason' => '入力ミス', 'note' => '創立記念'],
];
$rows = [
    ['work_date' => '2026-03-31', 'attendance_flag' => 'paid_leave', 'hourly_leave_minutes' => 0], // 管理を始めた日より前
    ['work_date' => '2026-04-10', 'attendance_flag' => 'paid_leave', 'hourly_leave_minutes' => 0],
    ['work_date' => '2026-05-11', 'attendance_flag' => 'half_day_am', 'hourly_leave_minutes' => 0],
    ['work_date' => '2026-06-01', 'attendance_flag' => 'hourly_leave', 'hourly_leave_minutes' => 90],
    ['work_date' => '2027-02-01', 'attendance_flag' => 'paid_leave', 'hourly_leave_minutes' => 0], // 先の予定
];
$settings = ['start_date' => '2026-04-01', 'notice_after_months' => 9];
$s = S::build($grants, $rows, $settings, '2026-12-21', 480);

t('1日分は8時間', $s['day_hours'], 8);
t('管理を始めた日より前は数えない', count($s['usages']), 4);
// 3日と2時間 + 10日 = 13日と2時間（取り消しは数えない）− 1日 − 半日 − 2時間 = 11.5日
t('残日数', \IMS\Module\PaidLeave\BalanceCalculator::label((int) $s['balance']['remaining'], 8), '11.5日');
t('先の予定は別', $s['balance']['scheduled'], 16);
t('いちばん近い有効期限は移行分', $s['balance']['next_expiry']['date'], '2027-03-31');
t('前回の付与は取り消しを飛ばす', (int) $s['last_grant']['id'], 2);
t('年5日：1.5日 / 5日（時間休は数えない）', [$s['five']['current']['taken'], $s['five']['current']['required']], [1.5, 5.0]);
t('年5日：9か月たっていない → ok', $s['five_state'], S::FIVE_OK);
t('時間休の残り：40 − 2 = 38時間', [$s['hourly']['limit_hours'], $s['hourly']['used_hours'], $s['hourly']['remaining_hours']], [40, 2, 38]);

$s2 = S::build($grants, $rows, $settings, '2027-01-05', 480);
t('9か月を過ぎて未達 → お知らせ', $s2['five_state'], S::FIVE_NOTICE);
$s3 = S::build($grants, $rows, $settings, '2027-04-05', 480);
t('期限を過ぎて未達 → 期限切れ', $s3['five_state'], S::FIVE_OVERDUE);
t('期限切れは1年たったら一覧の色から外す', S::five_state($s3['five']['periods'], '2028-04-01'), S::FIVE_OK);
t('付与が無い人', [S::build([], [], $settings, '2026-12-21', 480)['five_state'], S::build([], [], $settings, '2026-12-21', 480)['last_grant']], [S::FIVE_OK, null]);
t('所定7.5時間 → 1日分8時間', S::build([], [], $settings, '2026-12-21', 450)['day_hours'], 8);
t('所定0分 → 8時間とみなす', S::build([], [], $settings, '2026-12-21', 0)['day_hours'], 8);

t('表示：日数', [S::amount_label(11.0, 0), S::amount_label(3.0, 5), S::amount_label(0.0, 4), S::amount_label(0.5, 0)], ['11日', '3日と5時間', '4時間', '0.5日']);
t('表示：区分', [S::usage_label(['kind' => 'full']), S::usage_label(['kind' => 'half']), S::usage_label(['kind' => 'hourly', 'hours' => 2])], ['全日', '半日', '時間休（2時間）']);
t('表示：種別', [S::grant_type_label('statutory'), S::grant_type_label('opening'), S::grant_type_label('extra')], ['法定の付与', '移行時の残日数', '会社独自の追加付与']);

// CSV
$s['grants'] = $grants;
$s['terms']  = ['hire_date' => '2025-10-01', 'weekly_work_days' => '5', 'annual_work_days' => '', 'end_date' => ''];
$entry = ['code' => '1001', 'name' => '山田 太郎', 'org' => '本社', 'employment_status' => '在籍', 'status' => $s];
$sum = L::summary_rows([$entry]);
t('一覧CSV：見出し', $sum[0], L::SUMMARY_HEADER);
t('一覧CSV：列の数がそろう', count($sum[1]), count(L::SUMMARY_HEADER));
t('一覧CSV：中身', array_slice($sum[1], 0, 10), ['1001', '山田 太郎', '本社', '在籍', '2025-10-01', '2026-04-01', '10日', '11.5日', '2027-03-31', '1.5日']); // 古い付与から使う（3日と2時間 − 1日 − 半日 − 2時間）
t('一覧CSV：年5日', array_slice($sum[1], 10), ['2027-03-31', '5', '1.5', '3.5', '']);
$led = L::ledger_rows([$entry]);
t('管理簿CSV：付与3 + 取得4 + 見出し', count($led), 8);
t('管理簿CSV：日付の順', array_column(array_slice($led, 1), 3), ['2025-04-01', '2026-04-01', '2026-04-10', '2026-05-01', '2026-05-11', '2026-06-01', '2027-02-01']);
t('管理簿CSV：取り消しは備考に残す', $led[4][7], '取り消し（2026-05-02）入力ミス 創立記念');
t('管理簿CSV：取得の日数', [$led[3][5], $led[5][5], $led[6][5], $led[6][4]], ['1', '0.5', '', '時間休（2時間）']);
t('管理簿CSV：今日を渡すと先の取得は「予定」', [L::ledger_rows([$entry], '2026-12-21')[7][7], L::ledger_rows([$entry], '2026-12-21')[6][7], $led[7][7]], ['予定（まだ先の日）', '', '']);
$ref = $entry; $ref['status']['usages'][count($ref['status']['usages']) - 1]['approval_id'] = 12; $ref['status']['usages'][0]['approval_id'] = 0;
t('管理簿CSV：申請番号を備考に（予定と並べる・無ければ出さない）', [L::ledger_rows([$ref], '2026-12-21')[7][7], L::ledger_rows([$ref])[7][7]], ['申請番号 12　予定（まだ先の日）', '申請番号 12']);
t('状態の表示', [L::five_state_label('notice'), L::five_state_label('overdue'), L::five_state_label('ok')], ['お知らせ中（まだ届いていない）', '期限を過ぎて届かなかった', '']);
$csv = L::to_csv([['a', 'b,c'], ['"x"', '改行' . "\n" . 'あり']]);
t('CSV：BOM・CRLF・引用', $csv, "\xEF\xBB\xBF" . "a,\"b,c\"\r\n\"\"\"x\"\"\",\"改行\r\nあり\"\r\n");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
