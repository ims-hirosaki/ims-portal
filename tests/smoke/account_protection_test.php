<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
require IMS_SMOKE_ROOT . '/src/Module/User/AccountProtectionRules.php';
use IMS\Module\User\AccountProtectionRules as R;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

// A2：管理者アカウントは、管理者以外が編集・削除・権限変更できない
foreach (['edit_user', 'delete_user', 'remove_user', 'promote_user'] as $cap) {
    t("人事 → 管理者の $cap は止める", R::denies($cap, false, true), true);
    t("管理者 → 管理者の $cap は通す", R::denies($cap, true, true), false);
    t("人事 → 一般社員の $cap は止めない", R::denies($cap, false, false), false);
}
t('ほかの権限は関係ない', R::denies('edit_posts', false, true), false);
t('一覧の権限（edit_users）は対象外', R::denies('edit_users', false, true), false);

$roles = ['administrator' => 1, 'editor' => 2, 'author' => 3, 'contributor' => 4, 'subscriber' => 5,
          'general_staff' => 6, 'approver' => 7, 'hr_admin' => 8];
t('人事が選べる権限グループ', array_keys(R::editable_roles($roles, false)), ['general_staff', 'approver', 'hr_admin']);
t('管理者はそのまま', R::editable_roles($roles, true), $roles);
t('空でも壊れない', R::editable_roles([], false), []);
t('新規の初期値：人事は購読者を選べないので一般社員', R::default_role('subscriber', R::ASSIGNABLE_ROLES), 'general_staff');
t('新規の初期値：選べるならそのまま', R::default_role('subscriber', array_keys($roles)), 'subscriber');
t('新規の初期値：一般社員が既定ならそのまま', R::default_role('general_staff', R::ASSIGNABLE_ROLES), 'general_staff');
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
