<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5m-1 経費精算の領収書の判定（ReceiptRules）：名前・保存先の形・受け付ける形式と大きさ・ファイル名・開いてよい人
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
foreach (['ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalReviewCalculator', 'ReceiptRules'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ReceiptRules as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tok = str_repeat('a1', 16);

t('token：32桁の小文字英数字だけ', [R::is_token($tok), R::is_token(strtoupper($tok)), R::is_token(substr($tok, 1)), R::is_token('../' . substr($tok, 3))], [true, false, false, false]);
t('保存先の形', [R::is_path("2026/12/$tok.pdf"), R::is_path("2026/12/$tok.php"), R::is_path("../2026/12/$tok.pdf"), R::is_path("2026/12/../$tok.pdf"), R::is_path("/2026/12/$tok.pdf")], [true, false, false, false, false]);
t('保存先を作る', [R::path_for('2026/12', $tok, 'image/png'), R::path_for('2026/12', $tok, 'text/html'), R::path_for('2026/12', 'x', 'image/png')], ["2026/12/$tok.png", null, null]);

$mb = 10 * 1048576;
t('受け付ける', [R::upload_error(0, 'image/jpeg', 1000, $mb), R::upload_error(0, 'application/pdf', $mb, $mb)], [null, null]);
t('大きすぎる', R::upload_error(0, 'image/png', $mb + 1, $mb), 'ファイルが大きすぎます（10MB）。10MBまでのファイルにしてください。');
t('サーバーの上限で止まった', R::upload_error(1, '', 0, $mb), 'ファイルが大きすぎます。10MBまでのファイルにしてください。');
t('ファイルなし・空・途中で切れた', [R::upload_error(4, '', 0, $mb), R::upload_error(0, 'image/png', 0, $mb), R::upload_error(3, '', 10, $mb)],
  ['ファイルを選んでください。', 'ファイルが空です。別のファイルを選んでください。', 'ファイルを受け取れませんでした。もう一度お試しください。']);
t('形式は中身で見る（HTML・GIF・Word は不可）', [R::upload_error(0, 'text/html', 10, $mb), R::upload_error(0, 'image/gif', 10, $mb), R::upload_error(0, 'application/msword', 10, $mb)],
  array_fill(0, 3, '領収書は JPEG・PNG・PDF のファイルにしてください。'));

t('ファイル名：フォルダ・制御文字を取る', [R::clean_name('C:\\Users\\a\\領収書 1月.pdf', 'application/pdf'), R::clean_name("../../x\0y.png", 'image/png')], ['領収書 1月.pdf', 'xy.png']);
t('ファイル名：空なら既定の名前', [R::clean_name('', 'image/jpeg'), R::clean_name('   ', 'application/pdf')], ['領収書.jpg', '領収書.pdf']);
t('ファイル名：長すぎれば切る', mb_strlen(R::clean_name(str_repeat('あ', 150) . '.pdf', 'application/pdf')), 100);
t('大きさの表示', [R::size_label(10485760), R::size_label(1572864), R::size_label(358400), R::size_label(10)], ['10MB', '1.5MB', '350KB', '1KB']);
t('上限の設定値', [R::normalize_max_mb('10'), R::normalize_max_mb(' 50 '), R::normalize_max_mb(1), R::normalize_max_mb('0'), R::normalize_max_mb('51'), R::normalize_max_mb('2.5'), R::normalize_max_mb(['5']), R::normalize_max_mb(null)],
  [10, 50, 1, null, null, null, null, null]);

$now = 1800000000;
$x = R::split_expired([$tok => ['at' => $now - 86401], str_repeat('b', 32) => ['at' => $now - 100], 'bad' => ['at' => $now]], $now);
t('1日たったものだけ消す対象（壊れた行は捨てる）', [array_keys($x['expired']), array_keys($x['keep'])], [[$tok], [str_repeat('b', 32)]]);

t('A33：未提出の領収書は50件まで', [R::count_error(49), str_contains((string) R::count_error(50), '50件')], [null, true]);

$steps = [['approver_id' => 20, 'skipped' => false], ['approver_id' => 30, 'skipped' => false], ['approver_id' => 40, 'skipped' => true]];
t('開ける：本人（下書きも）', [R::can_view(10, 10, 'draft', null, false), R::can_view(10, 10, 'confirmed', $steps, false)], [true, true]);
t('開ける：ルートの承認者・人事', [R::can_view(20, 10, 'pending', $steps, false), R::can_view(30, 10, 'cancelled', $steps, false), R::can_view(99, 10, 'pending', $steps, true)], [true, true, true]);
t('開けない：ルート外・省略された承認者・未ログイン', [R::can_view(50, 10, 'pending', $steps, false), R::can_view(40, 10, 'pending', $steps, false), R::can_view(0, 10, 'pending', $steps, true)], [false, false, false]);
t('開けない：他人の下書き（人事でも）', R::can_view(99, 10, 'draft', $steps, true), false);
t('ブラウザで開く指定（日本語名）', R::disposition('領収書.pdf', 'application/pdf'), "inline; filename=\"receipt.pdf\"; filename*=UTF-8''%E9%A0%98%E5%8F%8E%E6%9B%B8.pdf");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
