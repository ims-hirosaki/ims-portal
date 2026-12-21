<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 5f-1 申請種別ごとの入力項目と入力チェック（05 §2.1・§5.1.1・§6.4。ApprovalFormDefinition）
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalTypeCatalog.php';
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalFormDefinition.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/ReceiptRules.php';
use IMS\Module\Approval\ApprovalFormDefinition as D;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$ctx = ['today' => '2026-12-17', 'business_ids' => [1, 2], 'trip_ids' => [50]];
$v = fn(string $k, array $in, bool $strict = true) => D::validate($k, $in, $strict, $ctx);
$err = fn(array $r) => $r['ok'] ? [] : $r['errors'];

// フォームのキー
t('初期の種別は type_code・追加した種別は custom（経費精算も 5m-1 から）', [D::form_key('paid_leave'), D::form_key('custom_3'), D::form_key('expense')], ['paid_leave', 'custom', 'expense']);
t('定義のあるフォーム', array_keys(D::definitions()), ['paid_leave', 'late_early', 'expense', 'overtime', 'business_trip', 'trip_allowance', 'custom']);
t('定義の無いフォームは申請できない', $err($v('unknown', [])), ['_form' => 'この申請の種類は、申請画面から申請できません。']);

// 5m-1 経費精算（領収書は1ファイル・必須）
$tok = str_repeat('c3', 16);
$ectx = $ctx + ['receipts' => [$tok => ['path' => "2026/12/$tok.pdf", 'name' => '領収書.pdf', 'mime' => 'application/pdf']]];
$ev = fn(array $in, bool $strict = true) => D::validate('expense', $in, $strict, $ectx);
$exp = ['expense_date' => '2026-12-10', 'payee' => '弘前文具店', 'amount' => '3,300', 'receipt_file' => $tok, 'business_id' => '2', 'purpose' => '会議用の文具'];
t('経費：受け付けて、領収書の名前・保存先・形式も入れる', $ev($exp), ['ok' => true, 'meta' => ['expense_date' => '2026-12-10', 'payee' => '弘前文具店', 'amount' => '3300', 'receipt_file' => $tok, 'business_id' => '2', 'purpose' => '会議用の文具',
  'receipt_name' => '領収書.pdf', 'receipt_path' => "2026/12/$tok.pdf", 'receipt_mime' => 'application/pdf']]);
t('経費：画面から送られた名前・保存先は使わない', $ev($exp + ['receipt_name' => 'x.php', 'receipt_path' => '../../wp-config.php'])['meta']['receipt_path'], "2026/12/$tok.pdf");
t('経費：提出では領収書が必須', $err($ev(['receipt_file' => ''] + $exp))['receipt_file'], '領収書のファイルを添付してください。');
t('経費：下書きなら領収書なしで保存できる', $ev(['receipt_file' => '', 'purpose' => ''] + $exp, false)['ok'], true);
t('経費：知らない token・他人の token は不可', [$err($ev(['receipt_file' => str_repeat('d', 32)] + $exp))['receipt_file'], $err($ev(['receipt_file' => '../x'] + $exp))['receipt_file']],
  ['領収書のファイルが見つかりません。もう一度添付してください。', '領収書のファイルが見つかりません。もう一度添付してください。']);
t('経費：付けられる領収書の情報が無いとき（ctx に receipts なし）も不可', isset($err(D::validate('expense', $exp, true, $ctx))['receipt_file']), true);
t('経費：金額は1円以上', $err($ev(['amount' => '0'] + $exp)), ['amount' => '金額は1円以上で入力してください。']);
t('経費：必須の項目', array_keys($err($ev([]))), ['expense_date', 'payee', 'amount', 'receipt_file', 'business_id', 'purpose']);

// 有給
$pl = ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25', 'reason' => ''];
t('有給（全日・2日）・理由は任意', $v('paid_leave', $pl), ['ok' => true, 'meta' => ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25']]);
t('終了日が開始日より前', array_keys($err($v('paid_leave', ['leave_end_date' => '2026-12-23'] + $pl))), ['leave_end_date']);
t('半日は1日だけ', str_contains($err($v('paid_leave', ['leave_type' => 'half_am'] + $pl))['leave_end_date'] ?? '', '1日だけ'), true);
$h = ['leave_type' => 'hourly', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-24', 'leave_time_start' => '09:00', 'leave_time_end' => '11:30'];
t('時間休：時間帯から時間数を求める', $v('paid_leave', ['leave_time_end' => '12:00'] + $h)['meta']['leave_hours'] ?? null, '3');
// A22：1時間単位・所定労働時間より短く
t('A22：時間休は1時間単位（2時間30分は不可）', str_contains($err($v('paid_leave', $h))['leave_time_end'] ?? '', '1時間単位'), true);
t('時間休：2時間ちょうどは 2', $v('paid_leave', ['leave_time_end' => '11:00'] + $h)['meta']['leave_hours'] ?? null, '2');
t('時間休：提出では時間帯が必須', array_keys($err($v('paid_leave', ['leave_time_start' => '', 'leave_time_end' => ''] + $h))), ['leave_time_start', 'leave_time_end']);
t('時間休：終了が開始より前は不可', array_keys($err($v('paid_leave', ['leave_time_end' => '08:00'] + $h))), ['leave_time_end']);
t('全日では時間帯を保存しない', array_key_exists('leave_time_start', $v('paid_leave', ['leave_time_start' => '09:00', 'leave_time_end' => '10:00'] + $pl)['meta']), false);
t('区分の選択肢外', array_keys($err($v('paid_leave', ['leave_type' => 'week'] + $pl))), ['leave_type']);

// 日付の範囲（前後1年）
t('1年前の日付はよい（事後申請）', $v('paid_leave', ['leave_start_date' => '2025-12-17', 'leave_end_date' => '2025-12-17'] + $pl)['ok'], true);
t('1年より前は不可', str_contains($err($v('paid_leave', ['leave_start_date' => '2025-12-16'] + $pl))['leave_start_date'] ?? '', '前後1年'), true);
t('1年より後は不可', isset($err($v('paid_leave', ['leave_end_date' => '2027-12-18'] + $pl))['leave_end_date']), true);
t('存在しない日付', isset($err($v('paid_leave', ['leave_start_date' => '2026-02-30'] + $pl))['leave_start_date']), true);
t('日付の形が違う', isset($err($v('paid_leave', ['leave_start_date' => '2026/12/24'] + $pl))['leave_start_date']), true);

// 遅刻・早退
$le = ['target_date' => '2026-12-17', 'late_early_type' => 'late', 'expected_time' => '10:30', 'reason' => '通院'];
t('遅刻・早退', $v('late_early', $le)['ok'], true);
t('時刻の形が違う', isset($err($v('late_early', ['expected_time' => '25:00'] + $le))['expected_time']), true);
t('理由は必須', $err($v('late_early', ['reason' => '　'] + $le)), ['reason' => '理由を入力してください。']);

// 残業（日をまたいでよい）
$ot = ['target_date' => '2026-12-17', 'overtime_start_time' => '22:00', 'overtime_end_time' => '01:00', 'reason' => '月末処理'];
t('日をまたぐ残業はよい', $v('overtime', $ot)['ok'], true);
t('日をまたぐかの判定', [D::is_overnight('22:00', '01:00'), D::is_overnight('18:00', '20:00')], [true, false]);
t('開始と終了が同じ時刻は不可', array_keys($err($v('overtime', ['overtime_end_time' => '22:00'] + $ot))), ['overtime_end_time']);

// 出張
$bt = ['trip_start_date' => '2027-01-10', 'trip_end_date' => '2027-01-12', 'destination' => '東京', 'purpose' => '研修', 'estimated_cost' => '45,000'];
t('出張：金額のカンマは取り除く', $v('business_trip', $bt)['meta']['estimated_cost'] ?? null, '45000');
t('概算費用は任意', $v('business_trip', ['estimated_cost' => ''] + $bt)['ok'], true);
t('金額は数字だけ', isset($err($v('business_trip', ['estimated_cost' => '4.5万'] + $bt))['estimated_cost']), true);
t('金額が大きすぎる', isset($err($v('business_trip', ['estimated_cost' => '10000001'] + $bt))['estimated_cost']), true);
t('目的地は200文字まで', isset($err($v('business_trip', ['destination' => str_repeat('あ', 201)] + $bt))['destination']), true);

// 出張手当
$ta = ['period_start' => '2027-01-10', 'period_end' => '2027-01-12', 'business_trip_approval_id' => '50', 'allowance_amount' => '6000', 'business_id' => '2', 'description' => '日当'];
t('出張手当', $v('trip_allowance', $ta)['ok'], true);
t('紐付けは任意', $v('trip_allowance', ['business_trip_approval_id' => ''] + $ta)['ok'], true);
t('他人・対象外の出張申請は紐付けられない', isset($err($v('trip_allowance', ['business_trip_approval_id' => '51'] + $ta))['business_trip_approval_id']), true);
t('選べない事業', isset($err($v('trip_allowance', ['business_id' => '9'] + $ta))['business_id']), true);
t('事業は提出で必須', $err($v('trip_allowance', ['business_id' => ''] + $ta))['business_id'] ?? null, '紐付け事業を選んでください。');

// 追加した種別（共通フォーム）
t('共通フォーム：内容だけで提出できる', $v('custom', ['content' => '備品を購入したい']), ['ok' => true, 'meta' => ['content' => '備品を購入したい']]);
t('共通フォーム：内容は必須', array_keys($err($v('custom', ['target_date' => '2026-12-20']))), ['content']);
t('複数行の内容は改行を残し、前後の空白を除く', $v('custom', ['content' => "  1行目\r\n2行目\t\n"])['meta']['content'], "1行目\n2行目");
t('2000文字まで', isset($err($v('custom', ['content' => str_repeat('あ', 2001)]))['content']), true);

// 下書き（$strict = false）
t('下書きは未入力でも保存できる', $v('paid_leave', [], false), ['ok' => true, 'meta' => []]);
t('下書きでも形式は見る', isset($err($v('paid_leave', ['leave_start_date' => '2026-13-01'], false))['leave_start_date']), true);
t('下書きでも入力済みの項目どうしの関係は見る', isset($err($v('paid_leave', ['leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-20'], false))['leave_end_date']), true);
t('配列などの値は形式不正', isset($err($v('custom', ['content' => ['x']], false))['content']), true);
t('定義に無い項目は保存しない', $v('custom', ['content' => 'x', 'user_id' => '99', '_route_snapshot' => 'x'], false)['meta'], ['content' => 'x']);

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
