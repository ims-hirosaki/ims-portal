<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 3));
define('ABSPATH', '/'); define('ARRAY_A', 'ARRAY_A');
}
namespace IMS\Module\Timecard {
  final class Settings {
    public static $min = 30; public static $url = '';
    public static function alert_threshold_min(): int { return self::$min; }
    public static function chat_webhook_url(): string { return self::$url; }
  }
}
namespace IMS\Support {
  final class Crypto { public static function decrypt(string $s): string { return substr($s, 4); } }
}
namespace IMS\Support\Google {
  final class ChatNotifier {
    public const RESOLVE_FILTER = 'ims_chat_retry_webhook';
    public static $sent = []; public static $targets = []; public static $ok = true; public static $throw = false;
    public static function init(): void {}
    public static function notify(string $url, string $text, string $target): bool { if (self::$throw) throw new \RuntimeException('接続できません'); self::$sent[] = [$url, $text]; self::$targets[] = $target; return self::$ok; }
  }
}
namespace IMS\Module\Approval {
  function error_log($m) { $GLOBALS['logged'][] = $m; return true; }
}
namespace {
// 5n-2 退勤打刻のときの残業時間のずれのアラート（実DB。OvertimeDivergenceAlert）：決裁完了の残業だけ・しきい値・複数申請はいちばん遅い予定・
// 宛先は申請者と承認者全員・通知先は打刻設定→稟議の通知先・送れなくても記録・例外は打刻に返さない
function current_time($f) { return '2027-01-15 19:32:05'; }
function get_userdata($id) { $n = [10 => '弘前 一郎', 20 => '上長 太郎', 30 => '人事 さくら']; return isset($n[$id]) ? (object) ['ID' => $id, 'display_name' => $n[$id]] : false; }
$GLOBALS['opt'] = [];
function get_option($k, $d = false) { return $GLOBALS['opt'][$k] ?? $d; }
function add_action($h, $cb, $p = 10, $n = 1) { $GLOBALS['hooks'][$h][] = $cb; }
function add_filter($h, $cb, $p = 10, $n = 1) { $GLOBALS['filters'][$h][] = $cb; }
function apply_filters($h, $v, ...$a) { foreach ($GLOBALS['filters'][$h] ?? [] as $cb) $v = $cb($v, ...$a); return $v; }
function do_action($h, ...$a) { foreach ($GLOBALS['hooks'][$h] ?? [] as $cb) $cb(...$a); }
require __DIR__ . '/miniwpdb.php';
mysqli_report(MYSQLI_REPORT_OFF);
class AlertWpdb extends MiniWpdb { public $insert_id = 0; function insert($t, $d) { $r = parent::insert($t, $d); $this->insert_id = (int) $this->get_var('SELECT LAST_INSERT_ID()'); return $r; } }
$wpdb = new AlertWpdb;
foreach (['Schema', 'ApprovalTypeCatalog', 'ApprovalStateMachine', 'ApprovalRouteResolver', 'ApprovalRepository', 'ApprovalNotifySettings', 'ApprovalNotificationBuilder', 'ApprovalViewParts', 'OvertimeDivergenceCalculator', 'OvertimeDivergence', 'OvertimeDivergenceAlert'] as $c) require IMS_SMOKE_ROOT . "/src/Module/Approval/$c.php";
require IMS_SMOKE_ROOT . '/src/Module/Timecard/Schema.php';
require IMS_SMOKE_ROOT . '/src/Support/Google/ChatText.php';
require IMS_SMOKE_ROOT . '/src/Support/Google/ChatRetryTarget.php';
use IMS\Module\Approval\OvertimeDivergenceAlert as A;
use IMS\Module\Approval\ApprovalRepository as R;
use IMS\Module\Approval\ApprovalRouteResolver as RR;
use IMS\Module\Timecard\Settings as TS;
use IMS\Support\Google\ChatNotifier as Chat;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }
function sent() { $s = Chat::$sent; Chat::$sent = []; return $s; }
$tables = ['wp_approval_types', 'wp_approvals', 'wp_approval_meta'];
foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
$wpdb->insert('wp_approval_types', ['type_code' => 'overtime', 'type_name' => '残業申請']); $ot = $wpdb->insert_id;
$wpdb->insert('wp_approval_types', ['type_code' => 'late_early', 'type_name' => '遅刻・早退申請']); $le = $wpdb->insert_id;
$steps = RR::encode_snapshot([['order' => 1, 'type' => 'first_approver', 'approver_id' => 20, 'skipped' => false], ['order' => 2, 'type' => 'final_approver', 'approver_id' => 30, 'skipped' => false], ['order' => 3, 'type' => 'specific_user', 'approver_id' => 20, 'skipped' => true]]);
$app = function (int $type, string $status, array $meta, int $uid = 10) use ($wpdb, $steps): int {
  $wpdb->insert('wp_approvals', ['user_id' => $uid, 'approval_type_id' => $type, 'status' => $status, 'current_step' => 1, 'total_steps' => 2]);
  $id = $wpdb->insert_id;
  foreach ($meta + ['_route_snapshot' => $steps] as $k => $v) $wpdb->insert('wp_approval_meta', ['approval_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
  return $id;
};
$ov = fn(string $d, string $s, string $e) => ['target_date' => $d, 'overtime_start_time' => $s, 'overtime_end_time' => $e, 'reason' => '締め作業'];
$alerts = fn(int $id) => R::divergence_alerts([$id])[$id] ?? [];

A::init();
t('退勤打刻のフックにつなぐ', count($GLOBALS['hooks']['ims_timecard_clocked_out'] ?? []), 1);

$a1 = $app($ot, 'confirmed', $ov('2027-01-15', '17:00', '18:00'));
$app($ot, 'pending', $ov('2027-01-15', '17:00', '21:00'));     // 審査中は見ない
$app($ot, 'confirmed', $ov('2027-01-16', '17:00', '18:00'));   // 別の日
$app($ot, 'confirmed', $ov('2027-01-15', '17:00', '18:00'), 11); // 別の人
$app($le, 'confirmed', ['target_date' => '2027-01-15']);       // 残業以外

TS::$url = 'https://chat.googleapis.com/v1/spaces/TC/messages';
t('しきい値未満なら送らない・記録しない', [A::check(10, '2027-01-15', '2027-01-15 18:29:59'), sent(), $alerts($a1)], [null, [], []]);
t('決裁完了の残業が無ければ何もしない', [A::check(12, '2027-01-15', '2027-01-15 23:00:00'), sent()], [null, []]);

do_action('ims_timecard_clocked_out', 10, '2027-01-15', '2027-01-15 19:32:40', 99);
$s = sent();
t('ずれがあれば打刻設定の通知先に1回送る', [count($s), $s[0][0] ?? ''], [1, 'https://chat.googleapis.com/v1/spaces/TC/messages']);
t('本文（宛先は申請者と承認者全員・飛ばしたステップは除く）', $s[0][1] ?? '', "【残業時間のずれを検知しました】\n弘前 一郎 さん、上長 太郎 さん、人事 さくら さんへ\n申請者 : 弘前 一郎\n対象日 : 2027年1月15日\n申請の予定終了 : 18:00\n実際の退勤打刻 : 19:32（＋1時間32分）\n勤怠集計は実際の打刻時刻を正として反映します。");
t('記録が残る', json_decode($alerts($a1)[0] ?? '{}', true), ['version' => 1, 'planned_end' => '2027-01-15 18:00:00', 'clock_out' => '2027-01-15 19:32:40', 'diff' => 92, 'threshold' => 30, 'notified' => 'sent', 'recorded_at' => '2027-01-15 19:32:05']);
t('記録は申請内容に混ざらない', array_keys(R::details_for([$a1])[$a1]['input']), ['target_date', 'overtime_start_time', 'overtime_end_time', 'reason']);

// 早く帰った場合も
t('早く帰った（−40分）も送る', [A::check(10, '2027-01-15', '2027-01-15 17:20:00'), count(sent()), count($alerts($a1))], ['sent', 1, 2]);

// 同じ日に2件 → 予定終了の遅いほうで比べる
$a2 = $app($ot, 'confirmed', $ov('2027-01-20', '17:00', '18:00'));
$a3 = $app($ot, 'confirmed', $ov('2027-01-20', '18:00', '20:00'));
t('2件あれば遅い予定（20:00）で比べる：20:10 はずれ無し', [A::check(10, '2027-01-20', '2027-01-20 20:10:00'), sent()], [null, []]);
t('20:45 は遅いほうの申請に記録', [A::check(10, '2027-01-20', '2027-01-20 20:45:00'), count($alerts($a2)), count($alerts($a3))], ['sent', 0, 1]);
sent();

// 日をまたぐ予定
$a4 = $app($ot, 'confirmed', $ov('2027-01-21', '22:00', '01:00'));
t('日をまたぐ予定（翌日1:00）と翌日 0:50 の退勤はずれ無し', A::check(10, '2027-01-21', '2027-01-22 00:50:00'), null);
TS::$min = 5;
t('しきい値は打刻設定（5分）', A::check(10, '2027-01-21', '2027-01-22 00:50:00'), 'sent');
TS::$min = 30;
$s = sent();
t('翌日の時刻の表示', explode("\n", $s[0][1])[4] . ' / ' . explode("\n", $s[0][1])[5], '申請の予定終了 : 翌日 1:00 / 実際の退勤打刻 : 翌日 0:50（−10分）');

// 通知先
TS::$url = '';
$GLOBALS['opt']['ims_approval_notify'] = ['global' => 'enc:https://chat.googleapis.com/v1/spaces/G/messages', 'types' => [$ot => 'enc:https://chat.googleapis.com/v1/spaces/OT/messages']];
A::check(10, '2027-01-15', '2027-01-15 19:00:00');
t('打刻設定が空なら稟議の通知先（残業の種類ごと）', sent()[0][0] ?? '', 'https://chat.googleapis.com/v1/spaces/OT/messages');
// A20：再送の予約に入るのは URL ではなく目印だけ。再送の直前に、打刻設定 → 稟議の通知先の順で取り直す
t('再送の目印は残業アラート＋残業申請の種類（URL は入らない）', end(Chat::$targets), 'overtime_divergence:' . $ot);
t('目印から通知先を取り直せる', apply_filters(Chat::RESOLVE_FILTER, '', 'overtime_divergence', $ot), 'https://chat.googleapis.com/v1/spaces/OT/messages');
TS::$url = 'https://chat.googleapis.com/v1/spaces/TC/messages';
t('取り直すときも打刻設定の通知先が先', apply_filters(Chat::RESOLVE_FILTER, '', 'overtime_divergence', $ot), 'https://chat.googleapis.com/v1/spaces/TC/messages');
TS::$url = '';
t('ほかの種類の目印には答えない', A::resolve_retry_webhook('', 'approval_type', $ot), '');
$GLOBALS['opt']['ims_approval_notify'] = ['global' => 'enc:https://chat.googleapis.com/v1/spaces/G/messages', 'types' => []];
A::check(10, '2027-01-15', '2027-01-15 19:00:00');
t('種類ごとが無ければ共通の通知先', sent()[0][0] ?? '', 'https://chat.googleapis.com/v1/spaces/G/messages');
$GLOBALS['opt'] = [];
$n = count($alerts($a1));
t('どこにも通知先が無ければ送らずに記録だけ', [A::check(10, '2027-01-15', '2027-01-15 19:00:00'), sent(), count($alerts($a1)) === $n + 1], ['no_room', [], true]);

// 送れなかった・例外
TS::$url = 'https://chat.googleapis.com/v1/spaces/TC/messages';
Chat::$ok = false;
t('1回目に送れなければ「送り直し中」で記録', A::check(10, '2027-01-15', '2027-01-15 19:00:00'), 'retrying');
Chat::$ok = true; Chat::$throw = true; $GLOBALS['logged'] = [];
do_action('ims_timecard_clocked_out', 10, '2027-01-15', '2027-01-15 19:00:00', 100);
t('例外は打刻に返さず記録だけ', count($GLOBALS['logged']), 1);
Chat::$throw = false;

foreach ($tables as $tb) $wpdb->query("DELETE FROM $tb");
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
