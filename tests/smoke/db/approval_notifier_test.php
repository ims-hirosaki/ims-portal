<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Attendance {
  final class BusinessRepository { public static function all(bool $inactive = true): array { return []; } }
}
namespace IMS\Support {
  final class UserRepository {
    public static function get_scheduled_work_hours(int $u): float { return 8.0; }
    public static function get_first_approver_id(int $u): ?int { return 20; }
    public static function get_final_approver_id(int $u): ?int { return 30; }
    public static function is_retired(int $u): bool { return false; }
  }
  final class Crypto { public static function decrypt(string $s): string { return substr($s, 4); } }
  final class Capabilities { public static bool $masters = true; public static function can_manage_masters(): bool { return self::$masters; } }
}
namespace IMS\Support\Google {
  // 送信の代わりに記録する（本物は HTTP で送り、失敗時は WP-Cron で再送する）
  final class ChatNotifier {
    public const RESOLVE_FILTER = 'ims_chat_retry_webhook';
    public static array $sent = []; public static array $targets = []; public static bool $throw = false;
    public static function init(): void {}
    public static function notify(string $url, string $text, string $target): bool { if (self::$throw) throw new \RuntimeException('接続できません'); self::$sent[] = [$url, $text]; self::$targets[] = $target; return true; }
  }
}
namespace IMS\Module\Approval {
  // 名前空間の中の error_log() はこちらが先に呼ばれる（組み込みの error_log は上書きできないため）
  function error_log($m) { $GLOBALS['logged'][] = $m; return true; }
  final class AdminApprovalsPage { public static function url(array $a = []): string { return 'https://portal.example.jp/wp-admin/admin.php?page=ims-approvals&id=' . ($a['id'] ?? ''); } }
}
namespace {
// 5i・5l-3 通知（実DB）：提出・承認・決裁完了・差し戻し・却下・管理者取消で、だれ宛てに・どのルームへ送るか／未設定なら送らない／送信で例外が起きても業務処理は止めない
class WP_Error { private $c; private $m; private $d; function __construct($c = '', $m = '', $d = null) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v, $o = 0) { return json_encode($v, $o); }
function current_time($f) { return $f === 'Y-m-d' ? '2026-12-17' : ($f === 'Y' ? '2026' : '2026-12-17 10:00:00'); }
function get_userdata($id) { $n = [10 => '弘前 一郎', 20 => '上長 太郎', 30 => '人事 さくら']; return isset($n[$id]) ? (object) ['ID' => $id, 'display_name' => $n[$id]] : false; }
$GLOBALS['hooks'] = []; $GLOBALS['opt'] = []; $GLOBALS['logged'] = [];
function add_action($h, $cb, $p = 10, $n = 1) { $GLOBALS['hooks'][$h][] = $cb; }
function do_action($h, ...$a) { foreach ($GLOBALS['hooks'][$h] ?? [] as $cb) $cb(...$a); }
function apply_filters($h, $v, ...$a) { foreach ($GLOBALS['filters'][$h] ?? [] as $cb) $v = $cb($v, ...$a); return $v; }
function add_filter($h, $cb, $p = 10, $n = 1) { $GLOBALS['filters'][$h][] = $cb; }
function get_option($k, $d = false) { return $GLOBALS['opt'][$k] ?? $d; }
function home_url($p = '') { return 'https://portal.example.jp' . $p; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class NotifyTestWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new NotifyTestWpdb;
require IMS_SMOKE_ROOT . '/src/Support/DbTransaction.php';
require IMS_SMOKE_ROOT . '/src/Support/Google/ChatText.php';
require IMS_SMOKE_ROOT . '/src/Support/Google/ChatRetryTarget.php';
require IMS_SMOKE_ROOT . '/src/Module/Approval/LinkageFailure.php';
require IMS_SMOKE_ROOT . '/src/Module/Attendance/HourlyLeaveRule.php';
foreach (['Schema', 'ApprovalTypeCatalog', 'Seeder', 'RouteRepository', 'ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalReviewCalculator', 'ApprovalFormDefinition', 'ApprovalHistoryPresenter', 'ApprovalRepository', 'ApprovalService', 'ApprovalNotifySettings', 'ApprovalNotificationBuilder', 'ApprovalViewParts', 'ApprovalPage', 'ApprovalAdminPresenter', 'ApprovalNotifier'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
use IMS\Module\Approval\ApprovalService as S;
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\ApprovalNotifier;
use IMS\Module\Approval\RouteRepository;
use IMS\Module\Approval\Seeder;
use IMS\Support\Google\ChatNotifier as Chat;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
function sent() { $s = Chat::$sent; Chat::$sent = []; return $s; }
function head($text) { return explode("\n", $text)[0]; }
function last_line($text) { $l = explode("\n", $text); return end($l); }
foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'] as $tb) $wpdb->query("DELETE FROM $tb");
Seeder::seed_types();
$ids = array_column(RouteRepository::types(), 'id', 'type_code');
foreach (['paid_leave', 'late_early'] as $code) RouteRepository::save($ids[$code], [['step_order' => 1, 'approver_type' => 'first_approver', 'approver_user_id' => null], ['step_order' => 2, 'approver_type' => 'final_approver', 'approver_user_id' => null]], true);
ApprovalNotifier::init();
$leave = ['leave_type' => 'full', 'leave_start_date' => '2026-12-24', 'leave_end_date' => '2026-12-25', 'reason' => '帰省（ルームには載せない）'];

// 通知先が未設定なら送らない
$id = S::submit(10, $ids['paid_leave'], $leave, null)['id'];
t('通知先が未設定なら送らない', sent(), []);

$GLOBALS['opt']['ims_approval_notify'] = ['global' => 'enc:https://chat.googleapis.com/global', 'types' => [$ids['late_early'] => 'enc:https://chat.googleapis.com/late']];
$id = S::submit(10, $ids['paid_leave'], $leave, null)['id'];
$s = sent();
t('提出 → 共通のルームに1通', [count($s), $s[0][0]], [1, 'https://chat.googleapis.com/global']);
// A20：再送の予約に入るのは URL ではなく「どの申請の種類か」の目印だけ。再送の直前に設定から取り直す
t('再送の目印は申請の種類（URL は入らない）', end(Chat::$targets), 'approval_type:' . $ids['paid_leave']);
t('目印から通知先を取り直せる（共通）', apply_filters(Chat::RESOLVE_FILTER, '', 'approval_type', $ids['paid_leave']), 'https://chat.googleapis.com/global');
t('目印から通知先を取り直せる（種類ごと）', apply_filters(Chat::RESOLVE_FILTER, '', 'approval_type', $ids['late_early']), 'https://chat.googleapis.com/late');
t('ほかの種類の目印には答えない', ApprovalNotifier::resolve_retry_webhook('', 'overtime_divergence', $ids['paid_leave']), '');
t('宛先は第1ステップの承認者', head($s[0][1]), '【稟議】上長 太郎 さんへ：承認のお願い');
t('決裁画面への直リンク', last_line($s[0][1]), "確認・決裁はこちら：https://portal.example.jp/portal/approval/?tab=review&id=$id");
t('要約は載せ、理由は載せない', [str_contains($s[0][1], '内容：12月24日〜12月25日（全日）'), str_contains($s[0][1], '帰省')], [true, false]);

S::decide(20, $id, 'approve', '', 1);
$s = sent();
t('途中の承認 → 次の承認者・ステップ2', [head($s[0][1]), str_contains($s[0][1], 'ステップ 2/2'), str_contains($s[0][1], '上長 太郎 さんが承認しました')], ['【稟議】人事 さくら さんへ：承認のお願い', true, true]);
S::decide(30, $id, 'approve', '了解', 2);
$s = sent();
t('決裁完了 → 申請者・申請履歴へのリンク', [head($s[0][1]), last_line($s[0][1])], ['【稟議】弘前 一郎 さんへ：決裁完了', "詳しくはこちら：https://portal.example.jp/portal/approval/?tab=history&open=$id"]);

// 5l-3 管理者取消 → 申請者
\IMS\Support\Capabilities::$masters = false;
t('取り消せない人の操作では送らない', [S::cancel(20, $id, 'x')->get_error_code(), sent()], ['forbidden', []]);
\IMS\Support\Capabilities::$masters = true;
t('理由なしでは取り消せず送らない', [S::cancel(30, $id, ' ')->get_error_code(), sent()], ['validation', []]);
$wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => '_rollback_snapshot', 'meta_value' => '{"version":1,"type":"paid_leave","applied_flag":"paid_leave","days":[]}']);
t('取り消せる', S::cancel(30, $id, '二重申請のため'), true);
$s = sent();
t('管理者取消 → 申請者に1通（共通のルーム）', [count($s), $s[0][0], head($s[0][1])], [1, 'https://chat.googleapis.com/global', '【稟議】弘前 一郎 さんへ：管理者取消']);
t('取消した人・理由・勤怠を戻したこと・申請履歴のリンク', [str_contains($s[0][1], '人事 さくら さんが取り消しました'), str_contains($s[0][1], '取消の理由：二重申請のため'), str_contains($s[0][1], '勤怠や経費に反映した内容は、元に戻しています'), last_line($s[0][1])],
  [true, true, true, "詳しくはこちら：https://portal.example.jp/portal/approval/?tab=history&open=$id"]);
t('2回目は取り消せず送らない', [S::cancel(30, $id, 'x')->get_error_code(), sent()], ['invalid_status', []]);

// 種類ごとのルーム・差し戻し・再提出・却下
$le = ['target_date' => '2026-12-18', 'late_early_type' => 'late', 'expected_time' => '10:00', 'reason' => '通院'];
$id2 = S::submit(10, $ids['late_early'], $le, null)['id'];
t('種類ごとの通知先があればそのルーム', sent()[0][0], 'https://chat.googleapis.com/late');
S::decide(20, $id2, 'reject', "時刻を\n確認してください", 1);
$s = sent()[0][1];
t('差し戻し → 申請者・コメント・再提出のリンク', [head($s), str_contains($s, "コメント：時刻を\n確認してください"), last_line($s)], ['【稟議】弘前 一郎 さんへ：差し戻し', true, "直して再提出するときはこちら：https://portal.example.jp/portal/approval/?resubmit=$id2"]);
S::submit(10, $ids['late_early'], $le, $id2);
t('再提出 → 第1ステップの承認者に「再提出」', explode("\n", sent()[0][1])[1], '弘前 一郎 さんから遅刻・早退申請が再提出されました。');
S::decide(20, $id2, 'dismiss', '重複です', 1);
$s = sent()[0][1];
t('却下 → 申請者・コメント', [head($s), str_contains($s, 'コメント：重複です')], ['【稟議】弘前 一郎 さんへ：却下', true]);

// A34：コメントに書かれた全員の呼び出しは、ただの文字として送る
$id4 = S::submit(10, $ids['late_early'], $le, null)['id']; sent();
S::decide(20, $id4, 'reject', '<users/all> 直してください', 1);
t('A34：コメントの <users/all> は呼び出しにならない', str_contains(sent()[0][1], 'コメント：＜users/all＞ 直してください'), true);

// 取り下げ・下書きでは送らない
$id3 = S::submit(10, $ids['paid_leave'], $leave, null)['id']; sent();
S::withdraw(10, $id3, '');
S::save_draft(10, $ids['paid_leave'], [], null);
t('取り下げ・下書き保存では送らない', sent(), []);

// 送信で例外が起きても業務処理は止めない
Chat::$throw = true;
$r = S::submit(10, $ids['paid_leave'], $leave, null);
t('送信で例外が起きても提出は終わる', is_array($r) && $r['id'] > 0, true);
t('例外は記録だけする', str_contains(end($GLOBALS['logged']), '稟議の通知でエラーが起きました'), true);
t('決裁も止まらない', S::decide(20, $r['id'], 'approve', '', 1)['status'], 'pending');
Chat::$throw = false;

// A21：決裁の連動に失敗したら、稟議の通知先に1回だけ知らせる
$id5 = S::submit(10, $ids['paid_leave'], $leave, null)['id'];
S::decide(20, $id5, 'approve', '', 1); sent();
$GLOBALS['filters']['ims_approval_confirm_linkage'] = [fn($v) => new WP_Error('paid_leave_conflict', "2026-12-24 はすでに有給があります。\n管理者に連絡してください。")];
$r = S::decide(30, $id5, 'approve', '', 2);
$s = sent();
t('A21：決裁は戻り、理由を返す', [$r->get_error_code(), R::find($id5)['status']], ['paid_leave_conflict', 'pending']);
t('A21：送るのは連動失敗の1通だけ', count($s), 1);
$lines = explode("\n", $s[0][1]);
t('A21：通知先は種類の（共通の）ルーム', $s[0][0], 'https://chat.googleapis.com/global');
t('A21：宛先・申請番号・操作・エラー', [$lines[0], $lines[1], $lines[2], $lines[4]], ['【稟議】人事管理担当者・システム管理者の方へ：決裁の連動に失敗しました', "申請：#$id5 有給休暇申請（弘前 一郎 さん）", '操作：人事 さくら さんの最終承認', 'エラー：2026-12-24 はすでに有給があります。 管理者に連絡してください。']);
t('A21：管理画面の申請へのリンク', end($lines), "申請の確認はこちら：https://portal.example.jp/wp-admin/admin.php?page=ims-approvals&id=$id5");
t('A21：再送の目印は種類（URL は入らない）', end(Chat::$targets), 'approval_type:' . $ids['paid_leave']);
$GLOBALS['opt']['ims_approval_notify'] = [];
S::decide(30, $id5, 'approve', '', 2);
t('A21：通知先が無ければ送らない（記録は残る）', [sent(), (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_approval_meta WHERE approval_id = $id5 AND meta_key = '_linkage_failure'")], [[], 2]);
unset($GLOBALS['filters']['ims_approval_confirm_linkage']);

foreach (['wp_approval_types', 'wp_approval_routes', 'wp_approvals', 'wp_approval_meta', 'wp_approval_logs'] as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
