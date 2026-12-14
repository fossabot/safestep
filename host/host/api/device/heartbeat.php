<?php
declare(strict_types=1);

// POST /api/device/heartbeat.php
// Header: X-Device-Token: <64 hex chars>   (per-device token; only its SHA-256 is stored)
// Body:   {"device_name","detection_running","player_running",
//          "applied_announce","applied_version","agent_version"}
// Stores what the device reports and returns the desired settings. The server is
// always the source of truth; the device adopts whatever is returned.
require __DIR__ . '/../../lib/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    json_out(405, ['ok' => false, 'error' => 'method not allowed']);
}

// X-Device-Token is used instead of Authorization: Apache (mod_php) does not pass
// the Authorization header to PHP by default.
$token = $_SERVER['HTTP_X_DEVICE_TOKEN'] ?? '';
if (!is_string($token) || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
    usleep(500000);
    json_out(401, ['ok' => false, 'error' => 'unauthorized']);
}

$config = load_config();

try {
    $pdo = db_connect($config);

    // Who owns this token?
    $stmt = $pdo->prepare('SELECT device_name FROM devices WHERE token_hash = :h');
    $stmt->execute([':h' => hash_token($token)]);
    $owner = $stmt->fetchColumn();
    if ($owner === false) {
        usleep(500000);
        json_out(401, ['ok' => false, 'error' => 'unauthorized']);
    }

    $data = read_json_body();

    $device = $data['device_name'] ?? '';
    if (!valid_device_name($device)) {
        json_out(400, ['ok' => false, 'error' => 'invalid device_name']);
    }
    foreach (['detection_running', 'player_running', 'applied_announce'] as $k) {
        if (!is_bool($data[$k] ?? null)) {
            json_out(400, ['ok' => false, 'error' => "invalid $k"]);
        }
    }
    $applied_version = $data['applied_version'] ?? null;
    if (!is_int($applied_version) || $applied_version < 0 || $applied_version > 4294967295) {
        json_out(400, ['ok' => false, 'error' => 'invalid applied_version']);
    }
    $agent_version = $data['agent_version'] ?? '';
    if (!is_string($agent_version) || preg_match('/^[A-Za-z0-9._-]{1,32}\z/', $agent_version) !== 1) {
        json_out(400, ['ok' => false, 'error' => 'invalid agent_version']);
    }

    // A valid token for another device must not be able to speak for this one.
    if (!hash_equals((string)$owner, $device)) {
        json_out(403, ['ok' => false, 'error' => 'forbidden']);
    }

    // last_seen_at uses the DB clock, never the device clock.
    $pdo->prepare(
        'INSERT INTO device_status
            (device_name, last_seen_at, detection_running, player_running,
             applied_announce, applied_version, agent_version)
         VALUES (:n, NOW(), :d, :p, :a, :v, :g)
         ON DUPLICATE KEY UPDATE
            last_seen_at = NOW(), detection_running = VALUES(detection_running),
            player_running = VALUES(player_running),
            applied_announce = VALUES(applied_announce),
            applied_version = VALUES(applied_version),
            agent_version = VALUES(agent_version)'
    )->execute([
        ':n' => $device,
        ':d' => $data['detection_running'] ? 1 : 0,
        ':p' => $data['player_running'] ? 1 : 0,
        ':a' => $data['applied_announce'] ? 1 : 0,
        ':v' => $applied_version,
        ':g' => $agent_version,
    ]);

    // Make sure a settings row exists (defaults: announce ON, version 1).
    $pdo->prepare('INSERT IGNORE INTO device_settings (device_name) VALUES (:n)')
        ->execute([':n' => $device]);
    $stmt = $pdo->prepare(
        'SELECT announce_enabled, version FROM device_settings WHERE device_name = :n'
    );
    $stmt->execute([':n' => $device]);
    $s = $stmt->fetch();
} catch (PDOException $e) {
    error_log('safestep heartbeat failed: ' . $e->getMessage());
    json_out(500, ['ok' => false, 'error' => 'server error']);
}

json_out(200, [
    'ok' => true,
    'announce_enabled' => (int)$s['announce_enabled'] === 1,
    'version' => (int)$s['version'],
]);
