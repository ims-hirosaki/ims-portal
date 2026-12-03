<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
}
namespace IMS\Module\Attendance {
  final class MonthlySummaryRepository { public static $row=null; public static function find(int $u,string $ym): ?array { return self::$row; } }
}
namespace {
// 4al 差し戻し理由は差し戻し中だけ画面に出す（再提出・承認・確定のあとは出さない。DBの記録は残す）
define('ABSPATH','/');
foreach (['MonthlySummaryCalculator','MonthlySummaryService'] as $c) require IMS_SMOKE_ROOT."/src/Module/Attendance/$c.php";
use IMS\Module\Attendance\MonthlySummaryCalculator as C;
use IMS\Module\Attendance\MonthlySummaryService as S;
use IMS\Module\Attendance\MonthlySummaryRepository as R;
$f=0; function t($n,$a,$e){global $f; if($a===$e){echo "OK  $n\n";}else{$f++;echo "NG  $n: ".var_export($a,true)." != ".var_export($e,true)."\n";}}

t('チェック者の差し戻し中は出す', C::visible_rejection_comment('rejected_by_checker','距離を確認してください'), '距離を確認してください');
t('最終承認者の差し戻し中は出す', C::visible_rejection_comment('rejected_by_admin','時間を直してください'), '時間を直してください');
foreach (['draft','submitted','checked','confirmed'] as $st) {
  t("{$st} では出さない（以前の理由が残っていても）", C::visible_rejection_comment($st,'以前の理由'), null);
}
t('差し戻し中でも理由が空なら null', [C::visible_rejection_comment('rejected_by_admin',null), C::visible_rejection_comment('rejected_by_admin','  ')], [null,null]);

// 画面はすべて status_summary() から理由を受け取る
R::$row=['status'=>'rejected_by_checker','rejection_comment'=>'距離を確認してください'];
t('差し戻し中：status_summary に理由が入る', S::status_summary(2,'2026-11')['rejection_comment'], '距離を確認してください');
R::$row=['status'=>'submitted','rejection_comment'=>'距離を確認してください'];
$s=S::status_summary(2,'2026-11');
t('再提出後：status_summary に以前の理由は入らない', [$s['status'],$s['rejection_comment']], ['submitted',null]);
R::$row=['status'=>'confirmed','rejection_comment'=>'距離を確認してください'];
t('確定後：入らない', S::status_summary(2,'2026-11')['rejection_comment'], null);
R::$row=null;
t('未提出（記録なし）：null', S::status_summary(2,'2026-11')['rejection_comment'], null);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
