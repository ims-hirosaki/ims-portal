<?php
// コマンドライン専用（wp eval-file から呼ぶ）。Web からは何もしない。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * 指定ユーザーのログイン Cookie を「名前=値; 名前=値」の形で出力する。
 *   wp eval-file tests/wp-env/login_cookie.php staff1 [json]
 * curl なら -b "$(…)"、Playwright なら cookie.sh staff1 --json の出力を context.addCookies() に渡す。
 */
$login = $args[0] ?? '';
$json  = in_array('json', $args, true);
$user  = get_user_by('login', $login);
if (!$user) {
    fwrite(STDERR, "ユーザーが見つかりません: {$login}\n");
    exit(1);
}
$expire = time() + DAY_IN_SECONDS;
$pairs  = [
    LOGGED_IN_COOKIE => wp_generate_auth_cookie($user->ID, $expire, 'logged_in'),
    AUTH_COOKIE      => wp_generate_auth_cookie($user->ID, $expire, 'auth'),
];
if ($json) {
    $host = (string) parse_url(home_url(), PHP_URL_HOST);
    $out  = [];
    foreach ($pairs as $name => $value) {
        $out[] = ['name' => $name, 'value' => $value, 'domain' => $host, 'path' => '/', 'expires' => $expire];
    }
    echo wp_json_encode($out);
} else {
    $s = [];
    foreach ($pairs as $name => $value) {
        $s[] = $name . '=' . $value;
    }
    echo implode('; ', $s);
}
