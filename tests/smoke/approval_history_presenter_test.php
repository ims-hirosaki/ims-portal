<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5g 申請履歴の表示（ApprovalHistoryPresenter）：要約・入力内容・承認ルートの進み具合・ログの表示名
define('ABSPATH', '/');
$root = dirname(__DIR__, 2);
require "$root/src/Module/Attendance/HourlyLeaveRule.php";
foreach (['ApprovalTypeCatalog', 'ApprovalStateMachine', 'ApprovalFormDefinition', 'ApprovalHistoryPresenter'] as $c) require "$root/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalHistoryPresenter as P;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// 要約
t('年休・全日の期間', P::summary('paid_leave', ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25'], '2026'), '12月24日〜12月25日（全日）');
t('年休・1日だけなら期間にしない', P::summary('paid_leave', ['leave_type' => 'half_pm', 'leave_start_date' => '2026-12-28', 'leave_end_date' => '2026-12-28'], '2026'), '12月28日（半日PM）');
t('年休・時間休は時間帯', P::summary('paid_leave', ['leave_type' => 'hourly', 'leave_start_date' => '2027-01-05', 'leave_time_start' => '09:00', 'leave_time_end' => '11:30'], '2026'), '2027年1月5日 09:00〜11:30（時間休）');
t('遅刻・早退', P::summary('late_early', ['target_date' => '2026-12-18', 'late_early_type' => 'late', 'expected_time' => '10:00'], '2026'), '12月18日 遅刻（10:00）');
t('残業・日をまたぐ', P::summary('overtime', ['target_date' => '2026-12-18', 'overtime_start_time' => '22:00', 'overtime_end_time' => '01:00'], '2026'), '12月18日 22:00〜翌01:00');
t('出張', P::summary('business_trip', ['trip_start_date' => '2027-01-10', 'trip_end_date' => '2027-01-12', 'destination' => '東京'], '2027'), '1月10日〜1月12日 東京');
t('出張手当', P::summary('trip_allowance', ['period_start' => '2027-01-10', 'period_end' => '2027-01-12', 'allowance_amount' => '12000'], '2027'), '1月10日〜1月12日 12,000円');
t('追加した種類：内容は30文字まで', P::summary('custom', ['amount' => '3500', 'content' => str_repeat('あ', 31)], '2026'), '3,500円 ' . str_repeat('あ', 30) . '…');
t('入力が無くても空文字', P::summary('overtime', [], '2026'), '');

// 入力内容
t('入力内容：選択肢・日付・時間数・任意の注記を外す', P::fields('paid_leave', ['leave_type' => 'hourly', 'leave_start_date' => '2026-12-28', 'leave_end_date' => '2026-12-28', 'leave_time_start' => '09:00', 'leave_time_end' => '11:30', 'leave_hours' => '2.5', 'reason' => ''], [], '2026'), [
  ['label' => '区分', 'value' => '時間休'], ['label' => '開始日', 'value' => '12月28日'], ['label' => '終了日', 'value' => '12月28日'],
  ['label' => '取得時間帯（開始）', 'value' => '09:00'], ['label' => '取得時間帯（終了）', 'value' => '11:30'], ['label' => '取得時間', 'value' => '2.5時間']]);
t('入力内容：金額・事業名・出張申請', P::fields('trip_allowance', ['allowance_amount' => '12000', 'business_id' => '2', 'business_trip_approval_id' => '5'], [2 => '氷河期支援'], '2026'), [
  ['label' => '紐付ける出張申請', 'value' => '出張申請 No.5'], ['label' => '手当金額（円）', 'value' => '12,000円'], ['label' => '紐付け事業', 'value' => '氷河期支援']]);
t('入力内容：（円・任意）は（円）に', P::fields('custom', ['amount' => '100'], [], '2026'), [['label' => '金額（円）', 'value' => '100円']]);
t('入力内容：消えた事業', P::fields('trip_allowance', ['business_id' => '9'], [], '2026'), [['label' => '紐付け事業', 'value' => '（削除された事業 No.9）']]);
// 5m-1 経費精算
$tok = str_repeat('e5', 16);
$exp = ['expense_date' => '2026-12-10', 'payee' => '弘前文具店', 'amount' => '3300', 'receipt_file' => $tok, 'receipt_name' => '1月分.pdf', 'receipt_path' => "2026/12/$tok.pdf", 'receipt_mime' => 'application/pdf', 'business_id' => '2', 'purpose' => '文具'];
t('経費の要約', P::summary('expense', $exp, '2026'), '12月10日 弘前文具店 3,300円');
t('経費の入力内容：領収書は元のファイル名（token・保存先は出さない）', P::fields('expense', $exp, [2 => '氷河期支援'], '2026'), [
  ['label' => '発生日', 'value' => '12月10日'], ['label' => '支払先', 'value' => '弘前文具店'], ['label' => '金額（円）', 'value' => '3,300円'],
  ['label' => '領収書', 'value' => '1月分.pdf', 'receipt' => true], ['label' => '紐付け事業', 'value' => '氷河期支援'], ['label' => '目的', 'value' => '文具']]);
t('経費の入力内容：領収書なし（下書き）なら行を出さない', count(P::fields('expense', ['receipt_file' => ''] + $exp, [], '2026')), 5);
t('入力内容：定義の無い種類はそのまま', P::fields(null, ['memo' => 'x', 'empty' => ''], [], '2026'), [['label' => 'memo', 'value' => 'x']]);

// 承認ルートの進み具合（2番目は本人のため省略。実ステップは3つ）
$steps = [['order' => 1, 'type' => 'first_approver', 'approver_id' => 4, 'skipped' => false], ['order' => 2, 'type' => 'specific_user', 'approver_id' => 2, 'skipped' => true],
          ['order' => 3, 'type' => 'final_approver', 'approver_id' => 5, 'skipped' => false], ['order' => 4, 'type' => 'specific_user', 'approver_id' => 6, 'skipped' => false]];
$st = fn($status, $cur) => array_column(P::route_progress($steps, $status, $cur), 'state');
t('審査中・ステップ2：済み・省略・いま・これから', $st('pending', 2), ['done', 'skipped', 'current', 'waiting']);
t('審査中・ステップ1', $st('pending', 1), ['current', 'skipped', 'waiting', 'waiting']);
t('差し戻し・ステップ3', $st('rejected', 3), ['done', 'skipped', 'done', 'returned']);
t('却下・ステップ1', $st('dismissed', 1), ['dismissed', 'skipped', 'waiting', 'waiting']);
t('決裁完了：すべて済み', $st('confirmed', 3), ['done', 'skipped', 'done', 'done']);
t('管理者取消：すべて済み', $st('cancelled', 3), ['done', 'skipped', 'done', 'done']);
t('取り下げ・ステップ2', $st('withdrawn', 2), ['done', 'skipped', 'waiting', 'waiting']);
t('承認者IDも返す', array_column(P::route_progress($steps, 'pending', 1), 'approver_id'), [4, 2, 5, 6]);

// ログ
$logs = [['action' => 'submitted'], ['action' => 'rejected'], ['action' => 'submitted'], ['action' => 'step_approved'], ['action' => 'final_approved']];
t('ログ：2回目の提出は再提出', array_column(P::log_entries($logs), 'label'), ['提出', '差し戻し', '再提出', '承認', '最終承認（決裁完了）']);
t('ログ：元の列は残す', P::log_entries([['action' => 'withdrawn', 'comment' => 'x']])[0], ['action' => 'withdrawn', 'comment' => 'x', 'label' => '取り下げ']);
$dl = [['action' => 'rejected', 'comment' => '1回目'], ['action' => 'submitted'], ['action' => 'rejected', 'comment' => '2回目']];
t('差し戻し中はいちばん新しい差し戻しを出す', P::last_decision($dl, 'rejected')['comment'], '2回目');
t('審査中には出さない', P::last_decision($dl, 'pending'), null);
t('却下の記録が無ければ null', P::last_decision($dl, 'dismissed'), null);

// 件数バッジ・日付
t('件数バッジは審査中と差し戻し', P::badge_count([['status' => 'pending'], ['status' => 'rejected'], ['status' => 'confirmed'], ['status' => 'withdrawn'], ['status' => 'pending']]), 3);
t('日付の形が違えばそのまま', P::date('不明', '2026'), '不明');

// 5n-2 システムの記録を時刻順に混ぜる
$le = [['action' => 'submitted', 'acted_at' => '2027-01-10 09:00:00'], ['action' => 'final_approved', 'acted_at' => '2027-01-15 19:32:05']];
t('システムの記録：時刻順・同じ時刻なら承認ログが先', array_column(P::with_system_entries($le, [['action' => 'divergence_alert', 'acted_at' => '2027-01-15 19:32:05'], ['action' => 'divergence_alert', 'acted_at' => '2027-01-12 18:40:00']]), 'action'), ['submitted', 'divergence_alert', 'final_approved', 'divergence_alert']);
t('システムの記録が無ければそのまま', P::with_system_entries($le, []), $le);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
