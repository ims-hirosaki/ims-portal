<?php
namespace {
// コマンドライン専用（プラグインと一緒にサーバーへ配置されても、Webからは何もしない）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('IMS_SMOKE_ROOT', dirname(__DIR__, 2));
define('ABSPATH', '/');
}
namespace IMS\Support\Google {
  // 名前空間の中の error_log() はこちらが先に呼ばれる
  function error_log($m) { $GLOBALS['logged'][] = $m; return true; }
}
namespace {
// A20：Google Chat の再送予約に、通知先のチャットルーム URL を入れない（ChatNotifier・ChatRetryTarget）
class WP_Error { private $m; function __construct($c = '', $m = '') { $this->m = $m; } function get_error_message() { return $this->m; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v) { return json_encode($v); }
$GLOBALS['http_ok'] = false; $GLOBALS['posted'] = []; $GLOBALS['cron'] = []; $GLOBALS['logged'] = []; $GLOBALS['filters'] = []; $GLOBALS['actions'] = [];
function wp_remote_post($url, $args) { $GLOBALS['posted'][] = $url; return $GLOBALS['http_ok'] ? ['code' => 200] : new WP_Error('x', 'つながりません'); }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_response_message($r) { return ''; }
function wp_remote_retrieve_body($r) { return ''; }
function wp_next_scheduled($h, $args) { foreach ($GLOBALS['cron'] as $e) { if ($e['hook'] === $h && $e['args'] === $args) return 1; } return false; }
function wp_schedule_single_event($ts, $h, $args) { $GLOBALS['cron'][] = ['hook' => $h, 'args' => $args]; return true; }
function add_action($h, $cb, $p = 10, $n = 1) {}
function do_action($h, ...$a) { $GLOBALS['actions'][] = $h; }
function add_filter($h, $cb, $p = 10, $n = 1) { $GLOBALS['filters'][$h][] = $cb; }
function apply_filters($h, $v, ...$a) { foreach ($GLOBALS['filters'][$h] ?? [] as $cb) $v = $cb($v, ...$a); return $v; }
require IMS_SMOKE_ROOT . '/src/Support/Google/ChatRetryTarget.php';
require IMS_SMOKE_ROOT . '/src/Support/Google/ChatNotifier.php';
use IMS\Support\Google\ChatNotifier as C;
use IMS\Support\Google\ChatRetryTarget as T;
$f = 0; function t($n, $a, $e) { global $f; if ($a === $e) { echo "OK  $n\n"; } else { $f++; echo "NG  $n: " . var_export($a, true) . ' != ' . var_export($e, true) . "\n"; } }

$secret = 'https://chat.googleapis.com/v1/spaces/AAA/messages?key=SECRET&token=TOKEN';
// 稟議モジュールの代わり：目印 approval_type:5 なら設定の URL を返す
$GLOBALS['room'] = $secret;
add_filter(C::RESOLVE_FILTER, function ($url, $kind, $id) { return ($kind === T::APPROVAL_TYPE && $id === 5) ? $GLOBALS['room'] : $url; });

// 目印
t('目印を作る', T::make(T::APPROVAL_TYPE, 5), 'approval_type:5');
t('目印を読む', T::parse('overtime_divergence:12'), ['kind' => 'overtime_divergence', 'id' => 12]);
t('URL は目印として読まない', T::parse($secret), null);
t('以前の形式（URL）を見分ける', [T::is_legacy_url($secret), T::is_legacy_url('approval_type:5')], [true, false]);

// 初回が失敗 → 再送を予約。予約には URL が入らない
t('初回の送信に失敗すると false', C::notify($secret, '本文', T::make(T::APPROVAL_TYPE, 5)), false);
t('再送が1件予約される', count($GLOBALS['cron']), 1);
$args = $GLOBALS['cron'][0]['args'];
t('予約の中身は目印・本文・回数だけ', $args, ['approval_type:5', '本文', 2]);
t('予約のどこにも URL・キー・トークンが入らない', str_contains(serialize($GLOBALS['cron']), 'SECRET') || str_contains(serialize($GLOBALS['cron']), 'chat.googleapis.com'), false);

// 再送：設定から URL を取り直して送る
$GLOBALS['http_ok'] = true; $GLOBALS['posted'] = [];
C::handle_retry(...$args);
t('再送では設定から取り直した URL に送る', $GLOBALS['posted'], [$secret]);

// 再送の直前に設定が変わっていたら、新しい URL に送る
$GLOBALS['room'] = 'https://chat.googleapis.com/v1/spaces/NEW/messages'; $GLOBALS['posted'] = [];
C::handle_retry('approval_type:5', '本文', 2);
t('設定を変えた後の再送は新しい通知先へ', $GLOBALS['posted'], ['https://chat.googleapis.com/v1/spaces/NEW/messages']);

// 再送の直前に設定が消されていたら、送らずに記録だけ
$GLOBALS['room'] = ''; $GLOBALS['posted'] = []; $GLOBALS['logged'] = []; $GLOBALS['actions'] = [];
C::handle_retry('approval_type:5', '本文', 2);
t('設定が消えていたら送らない', $GLOBALS['posted'], []);
t('記録と失敗の通知は残す', [count($GLOBALS['logged']), $GLOBALS['actions']], [1, ['ims_chat_notify_failed']]);
t('記録に URL を出さない', str_contains($GLOBALS['logged'][0], 'chat.googleapis.com'), false);

// 2回目も失敗 → 3回目を予約（やはり URL は入らない）
$GLOBALS['room'] = $secret; $GLOBALS['http_ok'] = false; $GLOBALS['cron'] = [];
C::handle_retry('approval_type:5', '本文', 2);
t('2回目に失敗すると3回目を予約（目印のまま）', $GLOBALS['cron'][0]['args'] ?? null, ['approval_type:5', '本文', 3]);
$GLOBALS['cron'] = []; $GLOBALS['logged'] = [];
C::handle_retry('approval_type:5', '本文', 3);
t('3回目に失敗したら予約せず記録', [count($GLOBALS['cron']), count($GLOBALS['logged'])], [0, 1]);

// 修正前に URL のまま予約された分：今回は送るが、次の予約に URL を入れない
$GLOBALS['cron'] = []; $GLOBALS['posted'] = []; $GLOBALS['logged'] = [];
C::handle_retry($secret, '本文', 2);
t('以前の形式の予約は1回だけ送る', $GLOBALS['posted'], [$secret]);
t('失敗しても URL で再予約しない', [count($GLOBALS['cron']), count($GLOBALS['logged'])], [0, 1]);

// 目印が無い呼び出し（読めない目印）は、URL を取り直せないので再送しない
$GLOBALS['cron'] = []; $GLOBALS['logged'] = [];
C::notify($secret, '本文', '');
t('目印が無ければ予約せず記録', [count($GLOBALS['cron']), count($GLOBALS['logged'])], [0, 1]);
echo $f ? "FAILED $f\n" : "ALL PASS\n"; exit($f ? 1 : 0);
}
