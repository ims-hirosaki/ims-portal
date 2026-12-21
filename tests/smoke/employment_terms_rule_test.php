<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/EmploymentTermsRule.php';
require IMS_SMOKE_ROOT . '/src/Module/User/Csv/CsvSchema.php';
require IMS_SMOKE_ROOT . '/src/Module/User/Csv/CsvImporter.php';
use IMS\Module\User\EmploymentTermsRule as R;
use IMS\Module\User\Csv\CsvSchema;
use IMS\Module\User\Csv\CsvImporter;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// 日付の形（09 §3.2）
t('Y-m-d はそのまま', R::parse_date('2026-04-01'), '2026-04-01');
t('Y/n/j は Y-m-d に', R::parse_date('2026/4/1'), '2026-04-01');
t('前後の空白は無視', R::parse_date(' 2026-4-1 '), '2026-04-01');
t('存在しない日付は不可', [R::parse_date('2026-02-30'), R::parse_date('2026-13-01')], [null, null]);
t('うるう日', [R::parse_date('2028-02-29'), R::parse_date('2027-02-29')], ['2028-02-29', null]);
t('形の違うものは不可', [R::parse_date('20260401'), R::parse_date('2026年4月1日'), R::parse_date('')], [null, null, null]);

// まとめて確かめる
$ok = R::validate(['hire_date' => '2020/4/1', 'retirement_date' => '', 'weekly_work_days' => '5', 'annual_work_days' => '']);
t('正しい入力：エラーなし・形をそろえる', $ok, ['values' => ['hire_date' => '2020-04-01', 'retirement_date' => '', 'weekly_work_days' => '5', 'annual_work_days' => ''], 'errors' => []]);
t('すべて空欄でもよい', R::validate([])['errors'], []);
t('入社日の形が違う', R::validate(['hire_date' => '4/1'])['errors'], ['入社日は「2026-04-01」または「2026/4/1」の形で入力してください（「4/1」）。']);
t('週の日数は1〜7', [R::validate(['weekly_work_days' => '0'])['errors'] !== [], R::validate(['weekly_work_days' => '8'])['errors'] !== [], R::validate(['weekly_work_days' => '7'])['errors']], [true, true, []]);
t('週の日数は整数だけ', [R::validate(['weekly_work_days' => '4.5'])['errors'] !== [], R::validate(['weekly_work_days' => '三'])['errors'] !== []], [true, true]);
t('年間の日数は1〜366', [R::validate(['annual_work_days' => '367'])['errors'] !== [], R::validate(['annual_work_days' => '216'])['values']['annual_work_days']], [true, '216']);
t('先頭の0は落とす', R::validate(['weekly_work_days' => '04'])['values']['weekly_work_days'], '4');
t('週と年間の両方があってもよい（年間を優先するのは計算側）', R::validate(['weekly_work_days' => '3', 'annual_work_days' => '150'])['errors'], []);

// 退職日と入社日の前後
t('退職日が入社日より前は不可', R::validate(['hire_date' => '2026-04-01', 'retirement_date' => '2026-03-31'])['errors'], ['退職日（2026-03-31）が入社日（2026-04-01）より前になっています。']);
t('入社日と同じ日の退職はよい', R::validate(['hire_date' => '2026-04-01', 'retirement_date' => '2026-04-01'])['errors'], []);
t('CSV：空欄の入社日は今の値で確かめる', R::validate(['retirement_date' => '2019-03-31'], ['hire_date' => '2020-04-01'])['errors'] !== [], true);
t('CSV：新しい入社日があれば今の値より優先', R::validate(['hire_date' => '2018-04-01', 'retirement_date' => '2019-03-31'], ['hire_date' => '2020-04-01'])['errors'], []);
t('CSV：空欄は values でも空（＝変えない）', R::validate(['hire_date' => ''], ['hire_date' => '2020-04-01'])['values']['hire_date'], '');

// 画面の注意
t('入社日・週の日数が無いとき', R::missing_notice('', '', ''), '入社日・週の所定労働日数が未登録のため、この社員の有給の付与日数を計算できません。');
t('年間の日数だけでもよい', R::missing_notice('2020-04-01', '', '200'), null);
t('入社日だけ無いとき', R::missing_notice('', '5', ''), '入社日が未登録のため、この社員の有給の付与日数を計算できません。');

// CSV の列（R〜U を後ろに足す。古い17列のCSVと並びが変わらない）
$keys = CsvSchema::keys();
t('CSVは21列', count($keys), 21);
t('A〜Q は今までどおり', [$keys[0], $keys[16]], ['employee_code', 'final_approver_code']);
t('R〜U は入社日・退職日・週・年間', array_slice($keys, 17), ['hire_date', 'retirement_date', 'weekly_work_days', 'annual_work_days']);
t('見出し', array_slice(CsvSchema::header_labels(), 17), ['入社日', '退職日', '週の所定労働日数', '年間の所定労働日数']);
t('R〜U 列の値を取り出す（無い列は空欄）', CsvImporter::terms_raw(['hire_date' => '2020/4/1', 'weekly_work_days' => '5']), ['hire_date' => '2020/4/1', 'retirement_date' => '', 'weekly_work_days' => '5', 'annual_work_days' => '']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
