<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5o-3 有給で通勤交通費を0円にしたお知らせ（PaidLeaveTravelNoticeCalculator）：本文・足す（同じ申請はまとめる）・消す・壊れた保存値
define('ABSPATH', '/');
require dirname(__DIR__, 2) . '/src/Module/Approval/PaidLeaveTravelNoticeCalculator.php';
use IMS\Module\Approval\PaidLeaveTravelNoticeCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

t('本文：1日', C::message(['2026-12-20'], '2026'), '有給申請が承認されたため、12月20日の通勤交通費を0円に変更しました。');
t('本文：複数日は古い順・重複なし', C::message(['2026-12-21', '2026-12-20', '2026-12-21'], '2026'), '有給申請が承認されたため、12月20日・12月21日の通勤交通費を0円に変更しました。');
t('本文：今年以外は年をつける', C::message(['2027-01-05'], '2026'), '有給申請が承認されたため、2027年1月5日の通勤交通費を0円に変更しました。');
t('本文：6日以上は「ほか N 日」', C::message(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07'], '2026'), '有給申請が承認されたため、12月1日・12月2日・12月3日・12月4日・12月5日ほか 2 日の通勤交通費を0円に変更しました。');
t('本文：日付が無い', C::message(['x', '2026-02-30'], '2026'), '');

$l = C::add([], 5, ['2026-12-20'], '2026-12-17 10:00:00');
$l = C::add($l, 7, ['2026-12-24'], '2026-12-17 11:00:00');
t('足す：新しい順', array_column($l, 'approval_id'), [7, 5]);
$l = C::add($l, 5, ['2026-12-19', '2026-12-20'], '2026-12-17 12:00:00');
t('足す：同じ申請は日付をまとめて先頭へ', $l[0], ['approval_id' => 5, 'dates' => ['2026-12-19', '2026-12-20'], 'created_at' => '2026-12-17 12:00:00']);
t('足す：日付が無ければ足さない', C::add($l, 9, [], 'x'), $l);
$many = [];
for ($i = 1; $i <= 25; $i++) $many = C::add($many, $i, ['2026-12-20'], 'x');
t('足す：上限20件（古いものから消す）', [count($many), $many[0]['approval_id'], end($many)['approval_id']], [20, 25, 6]);
t('消す', array_column(C::remove($l, 5), 'approval_id'), [7]);
t('壊れた保存値は捨てる', C::normalize(['x', ['approval_id' => 0, 'dates' => ['2026-12-20']], ['approval_id' => 3, 'dates' => ['bad']], ['approval_id' => 4, 'dates' => ['2026-12-20']]]), [['approval_id' => 4, 'dates' => ['2026-12-20'], 'created_at' => '']]);
t('保存値が配列でない', C::normalize(''), []);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
