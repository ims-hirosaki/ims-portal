<?php
// PHP 内蔵サーバー用のルーター（コマンドライン以外の SAPI＝本番の Apache 等では何もしない）。
// 実在するファイルはそのまま返し、それ以外は WordPress の index.php に渡す（パーマリンク対応）。
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }

$root = $_SERVER['DOCUMENT_ROOT'];
$path = urldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

if ($path !== '/' && is_file($root . $path)) {
    if (substr($path, -4) === '.php') {
        $_SERVER['SCRIPT_NAME'] = $path;
        $_SERVER['SCRIPT_FILENAME'] = $root . $path;
        chdir(dirname($root . $path));
        require $root . $path;
        return true;
    }
    return false; // 静的ファイルは内蔵サーバーに任せる
}
if (is_dir($root . $path) && is_file($root . rtrim($path, '/') . '/index.php')) {
    chdir($root . rtrim($path, '/'));
    require $root . rtrim($path, '/') . '/index.php';
    return true;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
chdir($root);
require $root . '/index.php';
