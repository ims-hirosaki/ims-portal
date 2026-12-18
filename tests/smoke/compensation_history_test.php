<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/CompensationHistoryCalculator.php';
use IMS\Module\User\CompensationHistoryCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$row = fn(int $id, int $amount, string $date, ?string $voided = null) => ['id' => $id, 'amount' => $amount, 'effective_date' => $date, 'voided_at' => $voided];
$ids = fn(array $rows) => array_map(static fn($r) => $r['id'], $rows);
$today = '2026-12-18';

// 今の金額
$rows = [$row(1, 5000, '2026-04-01'), $row(2, 6000, '2026-12-01'), $row(3, 8000, '2027-01-01')];
t('今日以前の最新', C::current($rows, $today)['id'] ?? null, 2);
t('未来の行は今の金額にしない', C::current([$row(3, 8000, '2027-01-01')], $today), null);
t('今日から適用の行は今の金額', C::current([$row(1, 5000, '2026-04-01'), $row(4, 7000, '2026-12-18')], $today)['id'] ?? null, 4);
t('同じ日付は後から登録した行', C::current([$row(5, 5000, '2026-12-01'), $row(6, 5500, '2026-12-01')], $today)['id'] ?? null, 6);
t('取り消した行は使わない', C::current([$row(1, 5000, '2026-04-01'), $row(2, 6000, '2026-12-01', '2026-12-18 10:00:00')], $today)['id'] ?? null, 1);
t('全部取り消し → なし', C::current([$row(1, 5000, '2026-04-01', '2026-12-18 10:00:00')], $today), null);
t('空文字の voided_at は有効扱い', C::current([$row(1, 5000, '2026-04-01', '')], $today)['id'] ?? null, 1);

// 予定
t('予定は未来の行を早い順', $ids(C::scheduled([$row(7, 9000, '2027-04-01'), $row(3, 8000, '2027-01-01'), $row(2, 6000, '2026-12-01')], $today)), [3, 7]);
t('取り消した予定は出さない', $ids(C::scheduled([$row(3, 8000, '2027-01-01', '2026-12-18 10:00:00')], $today)), []);

// 履歴（取り消しも含めて新しい順）
t('履歴は新しい順', $ids(C::history([$row(1, 5000, '2026-04-01'), $row(3, 8000, '2027-01-01'), $row(2, 6000, '2026-12-01', 'x')])), [3, 2, 1]);

// 入力の確かめ
t('両方空 → 変更なし', C::validate_change('', '', '基本給'), ['change' => null, 'error' => null]);
t('金額と日付 → 変更', C::validate_change('320000', '2027-01-01', '基本給'), ['change' => ['amount' => 320000, 'effective_date' => '2027-01-01'], 'error' => null]);
t('カンマ・全角数字も受け付ける', C::validate_change('３２０,０００', '2027-01-01', '基本給')['change']['amount'] ?? null, 320000);
t('0円も登録できる', C::validate_change('0', '2027-01-01', '手当')['change']['amount'] ?? null, 0);
t('日付が空 → エラー（今日を黙って使わない）', C::validate_change('5000', '', '手当')['error'], '手当：適用開始日を入れてください。');
t('日付だけ → エラー', C::validate_change('', '2026-12-01', '手当')['error'], '手当：適用開始日だけが入っています。新しい金額も入れてください。');
t('マイナス → エラー', C::validate_change('-1', '2026-12-01', '手当')['change'], null);
t('小数 → エラー', C::validate_change('1.5', '2026-12-01', '手当')['change'], null);
t('存在しない日付 → エラー', C::validate_change('5000', '2026-02-30', '手当')['error'], '手当：適用開始日の形が正しくありません。');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
