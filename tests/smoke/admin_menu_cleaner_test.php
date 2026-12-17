<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// 5r wp-admin の業務に関係ないメニューを隠す（AdminMenuCleaner）
define('ABSPATH', '/');
require dirname(__DIR__, 2) . '/src/Core/AdminMenuCleaner.php';
use IMS\Core\AdminMenuCleaner as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

t('システム管理者', C::audience(true, true), C::AUDIENCE_SYSTEM);
t('人事', C::audience(false, true), C::AUDIENCE_HR);
t('承認者・一般社員は対象外', C::audience(false, false), C::AUDIENCE_NONE);

$admin = ['index.php', 'separator1', 'edit.php', 'upload.php', 'edit.php?post_type=page', 'edit-comments.php',
    'ims-employees', 'ims-monthly-submissions', 'ims-businesses', 'ims-portal-settings', 'separator2',
    'themes.php', 'plugins.php', 'users.php', 'tools.php', 'options-general.php', 'cloudsecure-wp', 'separator-last'];
t('システム管理者は投稿・メディア・固定ページ・コメントだけ隠す', C::slugs_to_remove($admin, C::AUDIENCE_SYSTEM),
    ['edit.php', 'upload.php', 'edit.php?post_type=page', 'edit-comments.php']);

$hr = ['index.php', 'separator1', 'ims-employees', 'ims-monthly-submissions', 'ims-businesses', 'ims-portal-settings', 'separator2', 'profile.php', 'other-plugin', 'separator-last'];
t('人事はこのプラグインのメニュー以外すべて隠す', C::slugs_to_remove($hr, C::AUDIENCE_HR),
    ['index.php', 'separator1', 'separator2', 'profile.php', 'other-plugin', 'separator-last']);
t('対象外の人は何も隠さない', C::slugs_to_remove($admin, C::AUDIENCE_NONE), []);
t('空のスラッグは無視', C::slugs_to_remove(['', 'edit.php'], C::AUDIENCE_SYSTEM), ['edit.php']);

t('人事のダッシュボードは先頭の業務メニューへ', C::landing_slug($hr, C::AUDIENCE_HR), 'ims-employees');
t('システム管理者は移動しない', C::landing_slug($admin, C::AUDIENCE_SYSTEM), null);
t('業務メニューが無ければ移動しない', C::landing_slug(['index.php', 'profile.php'], C::AUDIENCE_HR), null);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
