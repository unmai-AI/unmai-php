<?php

// Route POST /auth/{action} here. Use HTTPS with server-side PHP sessions.
require dirname(__DIR__).'/vendor/autoload.php';

use Unmai\Auth\Auth;

header('Content-Type: application/json');
header('Cache-Control: private, no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json'
    || ! preg_match('~^/auth/([a-z]+)$~D', $_SERVER['REQUEST_URI'], $matches)) {
    http_response_code(400);
    exit;
}
session_start(['cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'use_strict_mode' => true]);
$_SESSION['unmai'] ??= [];
$auth = new Auth(getenv('SITE_ORIGIN'), getenv('UNMAI_CLIENT_ID'), getenv('UNMAI_CLIENT_SECRET'), getenv('UNMAI_CHAT') === '1');
try {
    $result = $auth->handle($matches[1], (array) json_decode(file_get_contents('php://input', false, null, 0, 4096), true),
        $_SESSION['unmai'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_ORIGIN'] ?? '', ($_SERVER['HTTPS'] ?? '') === 'on',
        static function () {
            if (! session_regenerate_id(true)) {
                throw new RuntimeException('Session unavailable.', 503);
            }
        });
    echo json_encode($result);
} catch (RuntimeException $e) {
    http_response_code(in_array($e->getCode(), [400, 401, 403, 409, 422, 429], true) ? $e->getCode() : 503);
    echo '{"error":"Authentication failed"}';
}
