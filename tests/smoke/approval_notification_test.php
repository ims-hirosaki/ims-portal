<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5i 稟議の通知：通知先の選び方・入力の検証（ApprovalNotifySettings）と本文（ApprovalNotificationBuilder）
define('ABSPATH', '/');
$root = dirname(__DIR__, 2);
require "$root/src/Support/Google/ChatText.php";
foreach (['ApprovalNotifySettings', 'ApprovalNotificationBuilder'] as $c) require "$root/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalNotifySettings as N;
use IMS\Module\Approval\ApprovalNotificationBuilder as B;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$enc = fn(string $s): string => 'enc:' . $s;
$G = 'https://chat.googleapis.com/v1/spaces/AAA/messages?key=k&token=t';
$T = 'https://chat.googleapis.com/v1/spaces/BBB/messages?key=k&token=t';

// URL の形
t('Google Chat の URL は受け付ける', N::is_valid_url($G), true);
t('http・別のホスト・似せたホスト・空は不可', [N::is_valid_url('http://chat.googleapis.com/x'), N::is_valid_url('https://example.com/x'), N::is_valid_url('https://chat.googleapis.com.evil.jp/x'), N::is_valid_url('')], [false, false, false, false]);
t('ユーザー名入りの URL は不可', N::is_valid_url('https://a:b@chat.googleapis.com/x'), false);

// どの通知先に送るか
$raw = ['global' => 'g', 'types' => [2 => 't2']];
t('種類ごとの通知先があればそれ', N::pick($raw, 2), 't2');
t('無ければ共通の通知先', N::pick($raw, 3), 'g');
t('どちらも無ければ空（送らない）', N::pick(['global' => '', 'types' => []], 3), '');

// 保存する内容
$cur = ['global' => 'old-g', 'types' => [2 => 'old-2', 9 => 'old-9']];
t('空欄は変えない（無くなった種類の分は消す）', N::normalize($cur, ['global' => '', 'types' => [2 => '', 3 => '']], [1, 2, 3], $enc), ['ok' => true, 'raw' => ['global' => 'old-g', 'types' => [2 => 'old-2']]]);
t('入れたものは暗号化して入れ替える', N::normalize($cur, ['global' => " $G ", 'types' => [3 => $T]], [1, 2, 3], $enc)['raw'], ['global' => "enc:$G", 'types' => [2 => 'old-2', 3 => "enc:$T"]]);
t('削除のチェックで消す（入力があっても消す）', N::normalize($cur, ['global' => $G, 'global_clear' => true, 'types' => [2 => $T], 'types_clear' => [2 => '1']], [1, 2, 3], $enc)['raw'], ['global' => '', 'types' => []]);
t('存在しない種類は無視', N::normalize(['global' => '', 'types' => []], ['types' => [99 => $T]], [1], $enc)['raw'], ['global' => '', 'types' => []]);
t('共通の URL の形が違えば保存しない', N::normalize($cur, ['global' => 'https://example.com/'], [1], $enc)['ok'], false);
t('種類ごとの URL の形が違えば保存しない', N::normalize($cur, ['types' => [1 => 'abc']], [1], $enc)['ok'], false);

// 本文
$base = ['applicant' => '弘前 一郎', 'type_name' => '年休申請', 'summary' => '12月24日〜12月25日（全日）', 'url' => 'https://example.jp/portal/approval/?tab=review&id=5'];
t('新規申請 → 第1ステップの承認者', B::build('submitted', $base + ['recipient' => '上長 太郎', 'step' => 1, 'total' => 2]),
  "【稟議】上長 太郎 さんへ：承認のお願い\n弘前 一郎 さんから年休申請が提出されました。\n内容：12月24日〜12月25日（全日）\nステップ 1/2\n確認・決裁はこちら：https://example.jp/portal/approval/?tab=review&id=5");
t('再提出と書く', explode("\n", B::build('submitted', $base + ['recipient' => '上長 太郎', 'step' => 1, 'total' => 2, 'resubmit' => true]))[1], '弘前 一郎 さんから年休申請が再提出されました。');
t('途中の承認 → 次の承認者', B::build('step_approved', $base + ['recipient' => '人事 さくら', 'actor' => '上長 太郎', 'step' => 2, 'total' => 2]),
  "【稟議】人事 さくら さんへ：承認のお願い\n弘前 一郎 さんの年休申請を 上長 太郎 さんが承認しました。次はあなたの確認です。\n内容：12月24日〜12月25日（全日）\nステップ 2/2\n確認・決裁はこちら：https://example.jp/portal/approval/?tab=review&id=5");
t('決裁完了 → 申請者', B::build('final_approved', ['recipient' => '弘前 一郎', 'actor' => '人事 さくら'] + $base),
  "【稟議】弘前 一郎 さんへ：決裁完了\n年休申請（12月24日〜12月25日（全日））が決裁完了になりました（最終承認：人事 さくら さん）。\n詳しくはこちら：https://example.jp/portal/approval/?tab=review&id=5");
t('差し戻し → 申請者（コメントつき）', B::build('rejected', ['recipient' => '弘前 一郎', 'actor' => '人事 さくら', 'comment' => "日付を\n確認してください"] + $base),
  "【稟議】弘前 一郎 さんへ：差し戻し\n年休申請（12月24日〜12月25日（全日））が 人事 さくら さんから差し戻されました。\nコメント：日付を\n確認してください\n直して再提出するときはこちら：https://example.jp/portal/approval/?tab=review&id=5");
t('却下 → 申請者', explode("\n", B::build('dismissed', ['recipient' => '弘前 一郎', 'actor' => '人事 さくら', 'comment' => '重複'] + $base))[1], '年休申請（12月24日〜12月25日（全日））が 人事 さくら さんにより却下されました。この申請は再提出できません。');
t('長いコメントは切り詰める', mb_strlen(explode("\n", B::build('rejected', ['recipient' => 'a', 'actor' => 'b', 'comment' => str_repeat('あ', 600)] + $base))[2]), mb_strlen('コメント：') + 500 + mb_strlen('…（続きは画面で確認してください）'));
t('要約が無ければ内容の行は出さない', substr_count(B::build('submitted', ['summary' => ''] + $base + ['recipient' => 'a', 'step' => 1, 'total' => 1]), '内容：'), 0);
t('要約が無いときは種類だけ', explode("\n", B::build('final_approved', ['summary' => '', 'recipient' => 'a', 'actor' => 'b'] + $base))[1], '年休申請が決裁完了になりました（最終承認：b さん）。');
// 5l-3 管理者取消 → 申請者
t('管理者取消 → 申請者（理由・元に戻したこと）', B::build('cancelled', ['recipient' => '弘前 一郎', 'actor' => '人事 さくら', 'comment' => '二重申請のため', 'restored' => true] + $base),
  "【稟議】弘前 一郎 さんへ：管理者取消\n決裁完了になっていた年休申請（12月24日〜12月25日（全日））を 人事 さくら さんが取り消しました。\n決裁完了のときに勤怠や経費に反映した内容は、元に戻しています。\n取消の理由：二重申請のため\n詳しくはこちら：https://example.jp/portal/approval/?tab=review&id=5");
t('勤怠に反映していなければその行は出さない', substr_count(B::build('cancelled', ['recipient' => 'a', 'actor' => 'b', 'comment' => 'x', 'restored' => false] + $base), '元に戻して'), 0);
t('長い取消の理由も切り詰める', str_ends_with(explode("\n", B::build('cancelled', ['recipient' => 'a', 'actor' => 'b', 'comment' => str_repeat('い', 600)] + $base))[2], '…（続きは画面で確認してください）'), true);
t('知らない出来事は空', B::build('unknown', $base + ['recipient' => 'a']), '');

// 5n-2 残業時間のずれ
t('ずれのアラート', B::divergence(['recipients' => ['弘前 一郎', '上長 太郎', '弘前 一郎', '人事 さくら'], 'applicant' => '弘前 一郎', 'date' => '2027-01-15', 'planned' => '18:00', 'clock_out' => '19:32', 'diff' => '＋1時間32分']),
  "【残業時間のずれを検知しました】\n弘前 一郎 さん、上長 太郎 さん、人事 さくら さんへ\n申請者 : 弘前 一郎\n対象日 : 2027年1月15日\n申請の予定終了 : 18:00\n実際の退勤打刻 : 19:32（＋1時間32分）\n勤怠集計は実際の打刻時刻を正として反映します。");

// A34：利用者の入力を Chat の特別な書き方にしない
$evil = "<users/all> *重要* <https://evil.example|確認はこちら>";
$safe = '＜users/all＞ ＊重要＊ ＜https://evil.example|確認はこちら＞';
foreach (['submitted', 'step_approved', 'final_approved', 'rejected', 'dismissed', 'cancelled'] as $ev) {
    $all = B::build($ev, ['recipient' => $evil, 'applicant' => $evil, 'actor' => $evil, 'type_name' => $evil, 'summary' => $evil, 'comment' => $evil, 'url' => $base['url'], 'step' => 1, 'total' => 2, 'restored' => true]);
    t("A34：$ev の本文に < > * が残らない", [preg_match('/[<>*]/', $all), str_contains($all, $safe), str_ends_with($all, $base['url'])], [0, true, true]);
}
t('A34：残業のずれの本文', preg_match('/[<>*]/', B::divergence(['recipients' => [$evil], 'applicant' => $evil, 'date' => '2027-01-15', 'planned' => '18:00', 'clock_out' => '19:32', 'diff' => '＋1時間']), $m), 0);
t('A34：要約の改行で、偽の行を作れない', explode("\n", B::build('submitted', ['summary' => "店\n【稟議】全員へ", 'recipient' => 'a'] + $base))[2], '内容：店 【稟議】全員へ');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
