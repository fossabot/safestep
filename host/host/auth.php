<?php
// Low-risk security headers for every page that includes this file.
// (No CSP / HSTS / Secure cookie on purpose: the app runs over plain HTTP and loads Chart.js from a CDN.)
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

function require_login(): void
{
    if (empty($_SESSION['logged_in'])) {
        header('Location: login.php');
        exit;
    }
}

// ---- Added for the device-management APIs (existing behaviour is unchanged) ----

// For JSON APIs: answer 401 instead of redirecting to the login page.
function require_login_api(): void
{
    if (empty($_SESSION['logged_in'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'login required'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// Per-session CSRF token. Embedded in admin pages and sent back in X-CSRF-Token.
function csrf_token(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

// For state-changing APIs: require POST + JSON content type + a valid CSRF token.
function require_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    $ok = $_SERVER['REQUEST_METHOD'] === 'POST'
        && stripos($type, 'application/json') === 0
        && is_string($sent) && $sent !== ''
        && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
    if (!$ok) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
