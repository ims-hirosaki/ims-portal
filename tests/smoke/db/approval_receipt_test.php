<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Attendance {
  final class BusinessRepository { public static function all(bool $inactive = true): array { return [['business_id' => 1], ['business_id' => 2]]; } }
}
namespace IMS\Support {
  final class UserRepository {
    public static function get_scheduled_work_hours(int $u): float { return 8.0; }
    public static function get_first_approver_id(int $u): ?int { return 20; }
    public static function get_final_approver_id(int $u): ?int { return 30; }
    public static function is_retired(int $u): bool { return false; }
  }
  final class Capabilities { public static function can_manage_masters(): bool { return false; } }
}
namespace {
// 5m-1 経費精算の領収書（実DB。ApprovalService・ReceiptStore）：アップロードした本人だけが付けられる・付けたら使い回せない・再提出では付いているものを使える
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-17' : ($f === 'Y' ? '2026' : '2026-12-17 10:00:00'); }
$GLOBALS['um'] = []; $GLOBALS['opt'] = [];
function get_user_meta($u, $k, $s = false) { return $GLOBALS['um'][$u][$k] ?? ''; }
function update_user_meta($u, $k, $v) { $GLOBALS['um'][$u][$k] = $v; return true; }
function get_option($k, $d = false) { return $GLOBALS['opt'][$k] ?? $d; }
function wp_max_upload_size() { return 8 * 1048576; }
function get_userdata($id) { return in_array($id, [10, 11, 20, 30], true) ? (object) ["ID" => $id, "display_name" => "u$id"] : false; }
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['dir'] = sys_get_temp_dir() . '/ims_receipt_' . getmypid();
function wp_upload_dir($a = null, $b = true) { return ['basedir' => $GLOBALS['dir'], 'error' => false]; }
function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
$GLOBALS['unlink_ok'] = true;
function wp_delete_file($p) { if ($GLOBALS['unlink_ok']) unlink($p); }
function apply_filters($h, $v, ...$a) { return $v; }
function do_action($h, ...$a) {}
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class ReceiptTestWpdb extends MiniWpdb { public $insert_id = 0; public $usermeta = ''; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new ReceiptTestWpdb; $wpdb->usermeta = 'wp_usermeta_receipt_test';
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
foreach (['Schema', 'ApprovalTypeCatalog', 'Seeder', 'RouteRepository', 'ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalReviewCalculator', 'ApprovalFormDefinition', 'ApprovalRepository', 'ApprovalService', 'ReceiptRules', 'ReceiptStore'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalService as S;
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\ReceiptStore as Store;
use IMS\Module\Approval\RouteRepository;
use IMS\Module\Approval\Seeder;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
$tables = ['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
Seeder::seed_types();
$ids = array_column(RouteRepository::types(), 'id', 'type_code');
$type = $ids['expense'];
RouteRepository::save($type, [['step_order' => 1, 'approver_type' => 'first_approver', 'approver_user_id' => null]], true);
// アップロードした直後の状態をまねる（本物は ReceiptStore::upload が書く）
$uploaded = function (int $user, string $token, string $name = '領収書.pdf') { $GLOBALS['um'][$user]['_ims_receipt_uploads'][$token] = ['path' => "2026/12/$token.pdf", 'name' => $name, 'mime' => 'application/pdf', 'size' => 1000, 'at' => time()]; };
$pending = fn(int $user) => array_keys($GLOBALS['um'][$user]['_ims_receipt_uploads'] ?? []);
$a = str_repeat('a', 32); $b = str_repeat('b', 32); $c = str_repeat('c', 32); $x = str_repeat('f', 32);
$in = fn(string $tok) => ['expense_date' => '2026-12-10', 'payee' => '弘前文具店', 'amount' => '3300', 'receipt_file' => $tok, 'business_id' => '2', 'purpose' => '文具'];

t('申請画面で経費精算を選べる', in_array('expense', array_column(S::selectable_types(), 'form_key'), true), true);

// 下書き保存で付ける → アップロードしただけの一覧から外れる
$uploaded(10, $a, '1月分.pdf');
$d = S::save_draft(10, $type, $in($a), null);
t('下書きに付けられる', is_array($d) && $d['id'] > 0, true);
t('付けたら一覧から外れる（使い回せない・自動で消されない）', $pending(10), []);
t('申請に名前・保存先・形式が入る', array_intersect_key(R::input_meta($d['id']), array_flip(['receipt_file', 'receipt_name', 'receipt_path'])), ['receipt_file' => $a, 'receipt_name' => '1月分.pdf', 'receipt_path' => "2026/12/$a.pdf"]);
t('付いている領収書', Store::attached($d['id']), ['token' => $a, 'path' => "2026/12/$a.pdf", 'name' => '1月分.pdf', 'mime' => 'application/pdf']);
t('同じ下書きをもう一度保存しても付いたまま', S::save_draft(10, $type, $in($a), $d['id']), ['id' => $d['id']]);
t('別の申請には同じ領収書を付けられない', S::submit(10, $type, $in($a), null)->get_error_data()['errors']['receipt_file'], '領収書のファイルが見つかりません。もう一度添付してください。');

// 差し替えて提出
$uploaded(10, $b, '差し替え.pdf');
$r = S::submit(10, $type, $in($b), $d['id']);
t('差し替えて提出できる', $r, ['id' => $d['id']]);
t('提出後の領収書は差し替えたもの', [Store::attached($d['id'])['name'], $pending(10)], ['差し替え.pdf', []]);

// 他人がアップロードしたものは付けられない
$uploaded(11, $c);
t('他人の領収書は付けられない', isset(S::submit(10, $type, $in($c), null)->get_error_data()['errors']['receipt_file']), true);
t('提出では領収書が必須', S::submit(10, $type, $in(''), null)->get_error_data()['errors']['receipt_file'], '領収書のファイルを添付してください。');

// 差し戻し → 付いている領収書のまま再提出できる
S::decide(20, $d['id'], 'reject', '金額を確認してください', 1);
t('再提出：付いている領収書をそのまま使える', S::submit(10, $type, ['amount' => '3000'] + $in($b), $d['id']), ['id' => $d['id']]);
t('再提出後も同じ領収書', Store::attached($d['id'])['token'], $b);

// 何も付けていないアップロードは残る（1日たったら消す対象）
$uploaded(10, $x);
t('未使用のアップロードは一覧に残る', $pending(10), [$x]);

// アップロードの入口：ファイルなし
$e = Store::upload(10, ['error' => 4]);
t('ファイルが無ければ受け付けない', [$e->get_error_code(), $e->get_error_data()['errors']['receipt_file']], ['validation', 'ファイルを選んでください。']);
t('上限は設定とサーバーの小さいほう', [Store::max_mb(), Store::max_bytes()], [10, 8 * 1048576]);
$GLOBALS['opt']['ims_approval_files'] = ['max_mb' => 5];
t('上限の設定を使う', Store::max_bytes(), 5 * 1048576);

// A33：使われなくなったファイルの掃除
$file = fn(string $tok) => $GLOBALS['dir'] . "/approvals/2026/12/$tok.pdf";
$put  = function (int $user, string $tok, int $age = 0) use ($uploaded, $file) { $uploaded($user, $tok); $GLOBALS['um'][$user]['_ims_receipt_uploads'][$tok]['at'] = time() - $age; wp_mkdir_p(dirname($file($tok))); file_put_contents($file($tok), 'x'); return $tok; };
$tok = fn(string $s) => md5($s);
$GLOBALS['um'] = [];
$d1 = S::save_draft(10, $type, $in($put(10, $tok('d1a'))), null)['id'];
S::save_draft(10, $type, $in($tok('d1a')), $d1);
t('A33：同じ領収書のまま保存しても消さない', is_file($file($tok('d1a'))), true);
S::save_draft(10, $type, $in($put(10, $tok('d1b'))), $d1);
t('A33：下書きで差し替えたら前のファイルを消す', [is_file($file($tok('d1a'))), is_file($file($tok('d1b')))], [false, true]);
S::submit(10, $type, $in($put(10, $tok('d1c'))), $d1);
t('A33：下書きから差し替えて提出 → 前のファイルを消す', [is_file($file($tok('d1b'))), is_file($file($tok('d1c')))], [false, true]);
S::decide(20, $d1, 'reject', 'x', 1);
S::submit(10, $type, $in($put(10, $tok('d1d'))), $d1);
t('A33：提出したことのある領収書は、差し替えても残す', [is_file($file($tok('d1c'))), is_file($file($tok('d1d'))), Store::attached($d1)['token']], [true, true, $tok('d1d')]);
$d2 = S::save_draft(10, $type, $in($put(10, $tok('d2'))), null)['id'];
S::delete_draft(10, $d2);
t('A33：下書きを削除したらファイルも消す', is_file($file($tok('d2'))), false);
$d3 = S::save_draft(10, $type, $in($put(10, $tok('d3'))), null)['id'];
t('A33：他人は削除できず、ファイルも残る', [S::delete_draft(11, $d3)->get_error_code(), is_file($file($tok('d3')))], ['not_found', true]);
t('A33：下書きに付いている数', [R::count_draft_receipts(10), R::count_draft_receipts(11)], [1, 0]);
$GLOBALS['unlink_ok'] = false; S::delete_draft(10, $d3); $GLOBALS['unlink_ok'] = true;
t('A33：消せなかったら一覧に戻す（あとで消す）', [is_file($file($tok('d3'))), $pending(10)], [true, [$tok('d3')]]);

$wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->usermeta} (user_id int, meta_key varchar(100))");
$wpdb->query("DELETE FROM {$wpdb->usermeta}");
foreach ([10, 11] as $u) $wpdb->insert($wpdb->usermeta, ['user_id' => $u, 'meta_key' => '_ims_receipt_uploads']);
$put(10, $tok('new')); $put(10, $tok('justnow'), 86400 + 60); $put(10, $tok('old'), 86400 + 3700); $put(11, $tok('old11'), 86400 * 9);
$put(10, $tok('d1d'), 86400 * 9); // 申請に付いているのに一覧にも残ってしまった場合
t('A33：1日たったものは申請に付けられない', array_keys(Store::available(10, null)), [$tok('d3'), $tok('new')]);
Store::purge_all_unused();
t('A33：定期処理：全員分の古いものだけ消す', array_map(fn($k) => is_file($file($tok($k))), ['new', 'justnow', 'old', 'old11']), [true, true, false, false]);
t('A33：申請に付いているファイルは、一覧に残っていても消さない', is_file($file($tok('d1d'))), true);
t('A33：消したものは一覧からも外れる', [$pending(10), $pending(11)], [[$tok('d3'), $tok('new'), $tok('justnow')], []]);
$wpdb->query("DROP TABLE {$wpdb->usermeta}");
exec('rm -rf ' . escapeshellarg($GLOBALS['dir']));

foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
