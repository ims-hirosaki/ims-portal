<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5o-1 ダッシュボードの稟議の件数とバッジ（ApprovalDashboardCalculator）：🔔の数・タイルのバッジの色・ステータスカードの行
define('ABSPATH', '/');
require dirname(__DIR__, 2) . '/src/Module/Approval/ApprovalDashboardCalculator.php';
use IMS\Module\Approval\ApprovalDashboardCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

t('件数', C::counts(3, 1), ['pending' => 3, 'returned' => 1]);
t('🔔は合計', C::badge_total(C::counts(3, 1)), 4);
t('タイル：差し戻しがあれば朱', C::tile_badge(C::counts(3, 2)), ['text' => '差し戻し 2', 'tone' => 'danger']);
t('タイル：承認待ちだけなら金', C::tile_badge(C::counts(3, 0)), ['text' => '承認待ち 3', 'tone' => 'warning']);
t('タイル：どちらも無ければ出さない', C::tile_badge(C::counts(0, 0)), null);

t('カード：承認者で対応なし', C::status_card(C::counts(0, 0), true), ['tone' => 'neutral', 'lines' => [['label' => 'あなたへの承認待ち', 'count' => 0, 'tone' => 'neutral'], ['label' => '差し戻された申請', 'count' => 0, 'tone' => 'neutral']], 'empty' => '対応が必要な申請はありません']);
t('カード：スタッフには承認待ちの行を出さない', array_column(C::status_card(C::counts(0, 1), false)['lines'], 'label'), ['差し戻された申請']);
t('カード：スタッフでも指名されて承認待ちがあれば出す', array_column(C::status_card(C::counts(2, 0), false)['lines'], 'label'), ['あなたへの承認待ち', '差し戻された申請']);
t('カード：差し戻しがあれば朱', [C::status_card(C::counts(2, 1), true)['tone'], C::status_card(C::counts(2, 0), true)['tone'], C::status_card(C::counts(2, 1), true)['empty']], ['danger', 'warning', '']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
