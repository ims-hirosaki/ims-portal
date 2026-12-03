<?php
/**
 * Claude 用の WordPress 検証環境だけで読み込む mu-plugin（setup.sh が wp-content/mu-plugins/ にリンクする）。
 * 本番ではプラグインの一部として置かれるだけで、WordPress からは読み込まれない。
 *
 * ・外部への HTTP 送信をすべて止める（Google Chat 通知などが本物に飛ばないように）。
 *   止めた送信は debug.log に「[検証環境] 外部送信を止めました」と残す。
 *   プラグイン側には失敗（WP_Error）として返るので、「外部送信はベストエフォート」の確認にも使える。
 * ・WordPress.org への更新確認は、空の成功応答を返して黙らせる（ログが埋まらないように）。
 */
if (!defined('ABSPATH')) {
    exit;
}

add_filter('pre_http_request', static function ($pre, $args, $url) {
    $host = (string) wp_parse_url($url, PHP_URL_HOST);
    if (in_array($host, ['127.0.0.1', 'localhost'], true)) {
        return $pre;
    }
    if ($host === 'wordpress.org' || str_ends_with($host, '.wordpress.org')) {
        return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    }
    error_log(sprintf('[検証環境] 外部送信を止めました: %s %s', $args['method'] ?? 'GET', $url));
    return new WP_Error('ims_test_env_blocked', '検証環境では外部へ送信しません: ' . $host);
}, 1, 3);

// 自動更新・翻訳の自動取得もしない。
add_filter('automatic_updater_disabled', '__return_true');
