<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Approval/LinkageFailure.php';
require IMS_SMOKE_ROOT . '/src/Support/Google/ChatText.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalNotificationBuilder.php';
use IMS\Module\Approval\LinkageFailure as L;
use IMS\Module\Approval\ApprovalNotificationBuilder as B;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A21：記録の形
$r = L::record(L::CONFIRM, 30, 'paid_leave_conflict', "2026-12-24 はすでに有給があります。\n管理者に連絡してください。", '2026-12-21 10:00:00');
t('記録：操作・操作した人・コード・日時', [$r['operation'], $r['actor_id'], $r['code'], $r['at']], ['confirm', 30, 'paid_leave_conflict', '2026-12-21 10:00:00']);
t('記録：改行は空白にして1行に', $r['message'], '2026-12-24 はすでに有給があります。 管理者に連絡してください。');
t('記録：長いエラーは切り詰める', mb_strlen(L::record(L::CANCEL, 1, 'x', str_repeat('あ', 500), 'now')['message']), L::MESSAGE_MAX + 1);
t('記録：コード・内容が空でも埋める', [L::record(L::CONFIRM, 1, '', '', 'now')['code'], L::record(L::CONFIRM, 1, '', '', 'now')['message']], ['linkage_failed', '理由は返されませんでした。']);
t('記録：知らない操作は決裁完了として扱う', L::record('???', 1, 'x', 'y', 'now')['operation'], 'confirm');

// error_log の1行
$line = L::log_line(12, $r);
t('ログ：申請番号・何に失敗したか・コード・内容', [str_contains($line, '稟議 #12'), str_contains($line, '決裁完了の連動'), str_contains($line, 'paid_leave_conflict'), str_contains($line, 'すでに有給があります')], [true, true, true, true]);
t('ログ：取消の巻き戻し', str_contains(L::log_line(12, L::record(L::CANCEL, 1, 'x', 'y', 'now')), '管理者取消の巻き戻し'), true);

// Chat の文面
$d = ['approval_id' => 12, 'applicant' => '弘前 一郎', 'type_name' => '有給休暇申請', 'operation' => L::CONFIRM, 'actor' => '人事 さくら', 'error' => 'すでに有給があります。', 'at' => '2026-12-21 10:00:00', 'url' => 'https://portal.example.jp/wp-admin/admin.php?page=ims-approvals&id=12'];
$text = B::linkage_failed($d);
$lines = explode("\n", $text);
t('Chat：宛先は人事・管理者、決裁の連動の失敗', $lines[0], '【稟議】人事管理担当者・システム管理者の方へ：決裁の連動に失敗しました');
t('Chat：申請番号・種類・申請者', $lines[1], '申請：#12 有給休暇申請（弘前 一郎 さん）');
t('Chat：だれの操作か', $lines[2], '操作：人事 さくら さんの最終承認');
t('Chat：どうなったか（承認は戻した）', $lines[3], '結果：承認は取り消しました。申請は審査中のまま、勤怠・経費は変わっていません。');
t('Chat：エラー内容と日時', [$lines[4], $lines[5]], ['エラー：すでに有給があります。', '日時：2026-12-21 10:00:00']);
t('Chat：管理画面の申請へのリンク', end($lines), '申請の確認はこちら：https://portal.example.jp/wp-admin/admin.php?page=ims-approvals&id=12');
$c = explode("\n", B::linkage_failed(['operation' => L::CANCEL] + $d));
t('Chat：取消の巻き戻しの失敗', [$c[0], $c[2], $c[3]], ['【稟議】人事管理担当者・システム管理者の方へ：取消の巻き戻しに失敗しました', '操作：人事 さくら さんの管理者取消', '結果：取消はしていません。申請は決裁完了のまま、勤怠・経費も元のままです。']);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
