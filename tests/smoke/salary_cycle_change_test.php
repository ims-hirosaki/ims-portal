<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
spl_autoload_register(function($c){ if(str_starts_with($c,'IMS\\')){ $p=IMS_SMOKE_ROOT.'/src/'.str_replace('\\','/',substr($c,4)).'.php'; if(is_readable($p)) require $p; } });
use IMS\Module\Attendance\SalaryCycleSettings as S;
use IMS\Module\Attendance\MonthlySummaryCalculator as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A37：月の値は 01〜12 だけ
t('2026-12 は通す', C::is_valid_year_month('2026-12'), true);
t('2026-01 は通す', C::is_valid_year_month('2026-01'), true);
t('2026-13 は通さない', C::is_valid_year_month('2026-13'), false);
t('2026-00 は通さない', C::is_valid_year_month('2026-00'), false);
t('2026-1 は通さない', C::is_valid_year_month('2026-1'), false);

// A37：締め日の変更
t('変えないなら止めない', S::closing_change_block(false, true, 3, false), null);
t('確定済みがあれば変更不可', S::closing_change_block(true, true, 0, true), 'locked');
t('提出済み・チェック済みがあり、印が無ければ確認を求める', S::closing_change_block(true, false, 2, false), 'needs_confirm');
t('印があれば変えられる', S::closing_change_block(true, false, 2, true), null);
t('どちらも無ければ変えられる', S::closing_change_block(true, false, 0, false), null);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
