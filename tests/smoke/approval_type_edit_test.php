<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
// 5e 申請種別の管理の入力チェック（05 §2.1・§5.5。TypeEditCalculator）と、追加した種別のコード（ApprovalTypeCatalog）
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/Approval/ApprovalTypeCatalog.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/TypeEditCalculator.php';
use IMS\Module\Approval\TypeEditCalculator as E;
use IMS\Module\Approval\ApprovalTypeCatalog as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$msg = fn(array $r) => $r['ok'] ? 'ok' : $r['message'];

// 一覧の保存
$r = E::normalize_list(['3', '1', '2'], [1 => '有給休暇申請', 2 => ' 年休申請　', 3 => '残業申請'], [1 => '1', 3 => '1'], [1, 2, 3]);
t('送られた順が並び順・名前の前後の空白（全角も）を除く・チェックの無いものは無効', $r, ['ok' => true, 'rows' => [
    ['id' => 3, 'type_name' => '残業申請', 'is_active' => 1, 'sort_order' => 1],
    ['id' => 1, 'type_name' => '有給休暇申請', 'is_active' => 1, 'sort_order' => 2],
    ['id' => 2, 'type_name' => '年休申請', 'is_active' => 0, 'sort_order' => 3],
]]);
t('全部無効（チェックが1つも届かない）でも保存できる', array_column(E::normalize_list(['1', '2'], [1 => 'A', 2 => 'B'], null, [1, 2])['rows'], 'is_active'), [0, 0]);
t('名前が空', $msg(E::normalize_list(['1', '2'], [1 => 'A', 2 => '　'], [], [1, 2])), '2 番目の種類：名前を入力してください。');
t('名前が101文字', E::normalize_list(['1'], [1 => str_repeat('あ', 101)], [], [1])['ok'], false);
t('名前は100文字まで', E::normalize_list(['1'], [1 => str_repeat('あ', 100)], [], [1])['ok'], true);
t('同じ名前が2つ', $msg(E::normalize_list(['1', '2'], [1 => '申請', 2 => '申請'], [], [1, 2])), '「申請」という名前が2つあります。別の名前にしてください。');
t('改行・制御文字は取り除く', E::normalize_list(['1'], [1 => "出張\n申請\t"], [], [1])['rows'][0]['type_name'], '出張申請');
t('画面を開いた後に種類が増えていたら保存しない', str_contains($msg(E::normalize_list(['1', '2'], [1 => 'A', 2 => 'B'], [], [1, 2, 3])), '画面を開き直して'), true);
t('同じIDが2回なら保存しない', E::normalize_list(['1', '1'], [1 => 'A'], [], [1, 2])['ok'], false);
t('知らないIDなら保存しない', E::normalize_list(['1', '9'], [1 => 'A', 9 => 'B'], [], [1, 2])['ok'], false);
t('数字でないIDは不正', E::normalize_list(['1x'], [1 => 'A'], [], [1])['ok'], false);
t('入力が配列でない', E::normalize_list('1', [], [], [1])['ok'], false);

// 追加
t('追加の名前', E::normalize_new(' 備品購入申請 ', ['有給休暇申請']), ['ok' => true, 'type_name' => '備品購入申請']);
t('追加の名前が空', $msg(E::normalize_new('', [])), '名前を入力してください。');
t('すでにある名前は追加しない', $msg(E::normalize_new('有給休暇申請', ['有給休暇申請'])), '「有給休暇申請」はすでにあります。別の名前にしてください。');
t('配列などは空とみなす', E::normalize_new(['x'], [])['ok'], false);

// コード
t('初期の6種別は組み込み', array_map([C::class, 'is_builtin'], ['paid_leave', 'trip_allowance', 'custom_1', '']), [true, true, false, false]);
t('最初の追加は custom_1', C::next_custom_code(['paid_leave', 'overtime']), 'custom_1');
t('今ある最大の番号の次（番号を使い回さない）', C::next_custom_code(['custom_1', 'custom_3', 'paid_leave']), 'custom_4');
t('custom_ で始まっても数字でなければ数えない', C::next_custom_code(['custom_x', 'custom_2a']), 'custom_1');

echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
