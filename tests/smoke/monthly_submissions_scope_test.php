<?php
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
namespace IMS\Support {
  if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
  final class Capabilities {
    public static string $role = '';
    public static function can_approve(): bool { return in_array(self::$role, ['approver', 'hr_admin'], true); }
    public static function can_manage_users(): bool { return self::$role === 'hr_admin'; }
    public static function can_run_closing(): bool { return self::$role === 'hr_admin'; }
  }
  final class UserRepository {
    public static function get_first_approver_id(int $id): ?int { return [10 => 20, 11 => 21, 12 => null, 20 => 30, 21 => 20][$id] ?? null; }
  }
}
namespace {
define('ABSPATH', '/');
$root = dirname(__DIR__, 2);
class WP_User { public function __construct(public int $ID) {} }
require "$root/src/Module/Attendance/MonthlySummaryService.php";
require "$root/src/Module/Attendance/AdminMonthlySubmissionsPage.php";
use IMS\Module\Attendance\AdminMonthlySubmissionsPage as P;
use IMS\Support\Capabilities as C;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$all = array_map(fn($id) => new WP_User($id), [10, 11, 12, 20, 21, 30]);
$ids = fn(int $actor): array => array_map(fn($u) => $u->ID, P::visible_employees($all, $actor));
C::$role = 'approver';
t('承認者：担当する社員と本人だけ（担当外・確認者が未設定の社員は出ない）', $ids(20), [10, 20, 21]);
t('担当が1人の承認者', $ids(21), [11, 21]);
t('担当のいない承認者は本人だけ', $ids(12), [12]);
C::$role = 'hr_admin';
t('人事管理担当者は全員', $ids(30), [10, 11, 12, 20, 21, 30]);
C::$role = '';
t('権限が無ければ本人だけ', $ids(10), [10]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
