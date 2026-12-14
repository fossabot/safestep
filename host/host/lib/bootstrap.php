<?php
declare(strict_types=1);

// Shared helpers for the device-management APIs. Not an entry point.
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'bootstrap.php') {
    http_response_code(404);
    exit;
}

function load_config(): array
{
    return require '/var/www/private/config.php';
}

function db_connect(array $config): PDO
{
    $dsn = "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4";
    return new PDO($dsn, $config['db_user'], $config['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function json_out(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

// Same rule as event.php: letters, digits, "_" and "-", 1-64 characters.
function valid_device_name($v): bool
{
    return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $v) === 1;
}

function hash_token(string $token): string
{
    return hash('sha256', $token);
}

// A device is "online" if its last heartbeat is at most this many seconds old
// (heartbeat interval 15 s x 3). Override with 'offline_after_sec' in config.php.
const DEFAULT_OFFLINE_AFTER_SEC = 45;

function offline_after_sec(array $config): int
{
    $v = $config['offline_after_sec'] ?? DEFAULT_OFFLINE_AFTER_SEC;
    return is_int($v) && $v >= 10 && $v <= 3600 ? $v : DEFAULT_OFFLINE_AFTER_SEC;
}

// Read a small JSON request body (max 4096 bytes). Returns an array or sends 400.
function read_json_body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 4096);
    $data = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($data)) {
        json_out(400, ['ok' => false, 'error' => 'invalid json']);
    }
    return $data;
}
