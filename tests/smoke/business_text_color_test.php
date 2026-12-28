<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5ab-13：事業の文字の色（自動・指定・見づらい組み合わせ）と、事業マスタの入力チェック
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH','/');
class WP_Error { public function __construct(public $code='', public $message='') {} }
function is_wp_error($x){ return $x instanceof WP_Error; }
require IMS_SMOKE_ROOT.'/src/Module/Attendance/BusinessTextColor.php';
require IMS_SMOKE_ROOT.'/src/Module/Attendance/BusinessRepository.php';
use IMS\Module\Attendance\BusinessTextColor as C;
use IMS\Module\Attendance\BusinessRepository as R;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}
t('自動：紺は白', C::resolve('#1E3A5F', null), C::LIGHT);
t('自動：黒は白', C::resolve('#000000', null), C::LIGHT);
t('自動：黄は濃色', C::resolve('#FFEB3B', null), C::DARK);
t('自動：白は濃色', C::resolve('#ffffff', ''), C::DARK);
t('指定が優先', C::resolve('#FFEB3B', '#ff0000'), '#FF0000');
t('指定の形式違いは自動', C::resolve('#FFEB3B', 'red;x:y'), C::DARK);
t('背景の形式違いは従来の白', C::resolve('', null), C::LIGHT);
t('末尾の改行は形式違い', C::is_hex("#FFFFFF\n"), false);
t('黄に白は見づらい', C::is_hard_to_read('#FFEB3B', '#FFFFFF'), true);
t('黄に濃色は見やすい', C::is_hard_to_read('#FFEB3B', C::DARK), false);
$bad=[]; foreach(range(0,255,15) as $r) foreach(range(0,255,15) as $g) foreach(range(0,255,15) as $b){ $h=sprintf('#%02X%02X%02X',$r,$g,$b); if(C::is_hard_to_read($h,C::resolve($h,null))) $bad[]=$h; }
t('自動ならどの表示カラーでも見づらくならない', $bad, []);
t('暗い文字の判定', [C::is_darker_than_background('#FFEB3B',C::DARK), C::is_darker_than_background('#1E3A5F',C::LIGHT)], [true,false]);
$base=['business_code'=>'a','business_name'=>'A','color_code'=>'#ffeb3b'];
t('保存：空は自動（null）', R::validate_fields($base)['text_color'], null);
t('保存：指定は大文字', R::validate_fields($base+['text_color'=>'#ab12cd'])['text_color'], '#AB12CD');
t('保存：形式違いはエラー', is_wp_error(R::validate_fields($base+['text_color'=>'red'])), true);
echo $f? "FAILED $f\n" : "ALL PASS\n"; exit($f?1:0);
