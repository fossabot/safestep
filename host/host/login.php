<?php
require __DIR__ . '/auth.php';

$config = require '/var/www/private/config.php';
$error = '';

// --- Login throttling -------------------------------------------------------------------------
// After MAX_FAILURES consecutive failed logins from one client IP, that IP is locked out for
// LOCK_SEC seconds (default: 5 failures -> 15 minutes). A successful login clears the count.
// - The attempt is counted BEFORE the password is checked, so parallel requests cannot get more
//   than MAX_FAILURES password checks in before the lock applies. While locked, the password is
//   not checked at all.
// - State is kept in small files in the web container (no database change). Recreating the
//   container clears all locks; to unlock now: docker compose exec web rm -rf /tmp/safestep_login
// - Only REMOTE_ADDR is used (X-Forwarded-For can be forged).
// - If the state cannot be stored, login is allowed (and an error is logged) rather than locking
//   the administrator out.
// SAFESTEP_LOGIN_* environment variables override the defaults (mainly for testing).

function login_throttle_settings(): array
{
    $max = (int) (getenv('SAFESTEP_LOGIN_MAX_FAILURES') ?: 5);
    $lock = (int) (getenv('SAFESTEP_LOGIN_LOCK_SEC') ?: 900);
    $dir = getenv('SAFESTEP_LOGIN_STATE_DIR') ?: sys_get_temp_dir() . '/safestep_login';
    return [max(1, $max), max(1, $lock), $dir];
}

function login_throttle_path(string $ip): string
{
    [, , $dir] = login_throttle_settings();
    return $dir . '/' . hash('sha256', $ip) . '.json';
}

/** Count this attempt. Returns ['allowed' => bool, 'retry_after' => int seconds, 'locks_now' => bool]. */
function login_throttle_begin(string $ip): array
{
    [$max, $lock, $dir] = login_throttle_settings();
    $open = ['allowed' => true, 'retry_after' => 0, 'locks_now' => false];

    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        error_log("SafeStep login throttle: cannot create $dir (login is not limited)");
        return $open;
    }
    if (random_int(1, 50) === 1) {
        foreach (glob($dir . '/*.json') ?: [] as $old) {
            if (@filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
    }

    $fh = @fopen(login_throttle_path($ip), 'c+');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        error_log('SafeStep login throttle: cannot open the state file (login is not limited)');
        if ($fh !== false) {
            fclose($fh);
        }
        return $open;
    }

    $now = time();
    $state = json_decode((string) stream_get_contents($fh), true);
    if (!is_array($state)) {
        $state = [];
    }
    $state = ['count' => (int) ($state['count'] ?? 0), 'first' => (int) ($state['first'] ?? 0), 'until' => (int) ($state['until'] ?? 0)];

    if ($state['until'] > 0 && $state['until'] <= $now) {
        $state = ['count' => 0, 'first' => 0, 'until' => 0];                // the lock has expired
    } elseif ($state['until'] === 0 && $state['count'] > 0 && $now - $state['first'] > $lock) {
        $state = ['count' => 0, 'first' => 0, 'until' => 0];                // the counting window has passed
    }

    if ($state['until'] > $now) {
        $open = ['allowed' => false, 'retry_after' => $state['until'] - $now, 'locks_now' => false];
    } else {
        if ($state['count'] === 0) {
            $state['first'] = $now;
        }
        $state['count']++;
        if ($state['count'] >= $max) {
            $state['until'] = $now + $lock;
            $open['locks_now'] = true;
            $open['retry_after'] = $lock;
        }
    }

    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($state));
    fflush($fh);
    fclose($fh); // also releases the lock
    return $open;
}

function login_throttle_clear(string $ip): void
{
    @unlink(login_throttle_path($ip));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $gate = login_throttle_begin($ip);

    if (!$gate['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . $gate['retry_after']);
        $error = 'ログイン試行が多すぎます。約' . (int) ceil($gate['retry_after'] / 60) . '分後にもう一度お試しください。';
    } else {
        $user = $_POST['username'] ?? '';
        $pass = $_POST['password'] ?? '';

        // Non-string input (e.g. username[]=x) must fail the login, not raise a TypeError (HTTP 500).
        if (
            is_string($user) && is_string($pass) &&
            hash_equals($config['username'], $user) &&
            password_verify($pass, $config['password_hash'])
        ) {
            login_throttle_clear($ip);
            session_regenerate_id(true);
            $_SESSION['logged_in'] = true;
            header('Location: index.php');
            exit;
        }

        if ($gate['locks_now']) {
            http_response_code(429);
            header('Retry-After: ' . $gate['retry_after']);
            $error = 'ログインに失敗しました。試行回数の上限に達したため、約' . (int) ceil($gate['retry_after'] / 60) . '分間ロックされます。';
        } else {
            sleep(1);
            $error = 'ユーザー名またはパスワードが違います。';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>SafeStep ログイン</title>
<link rel="stylesheet" href="assets/login.css">
</head>
<body class="login-page">
<main class="login-layout">
<section class="brand-panel" aria-label="SafeStep AI">
    <div class="brand-lockup">
        <span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span>
        <span class="brand-name">SafeStep<span class="brand-ai">AI</span></span>
    </div>
    <div class="brand-message">
        <p class="eyebrow">SAFETY MONITORING</p>
        <h1>SafeStep<br>管理画面</h1>
        <p class="brand-caption">SECURE ACCESS <span aria-hidden="true">/</span> 01</p>
    </div>
    <div class="lane-art" aria-hidden="true">
        <span class="lane-line lane-line-one"></span>
        <span class="lane-line lane-line-two"></span>
        <span class="lane-line lane-line-three"></span>
        <span class="lane-node lane-node-one"></span>
        <span class="lane-node lane-node-two"></span>
        <span class="lane-node lane-node-three"></span>
        <span class="lane-arrow">↑</span>
    </div>
    <span class="panel-index">SS / CONTROL</span>
</section>

<section class="form-panel">
    <div class="form-content">
        <p class="form-kicker">ACCOUNT ACCESS</p>
        <h2>ログイン</h2>
        <p class="form-intro">登録済みのアカウント情報を入力してください。</p>
<?php if ($error !== ''): ?>
        <p class="login-error" id="login-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
        <form class="login-form" method="post">
            <div class="field">
                <label for="username">ユーザー名</label>
                <input id="username" type="text" name="username" autocomplete="username" required<?= $error !== '' ? ' aria-describedby="login-error"' : '' ?>>
            </div>
            <div class="field">
                <label for="password">パスワード</label>
                <input id="password" type="password" name="password" autocomplete="current-password" required>
            </div>
            <button type="submit">ログイン <span aria-hidden="true">→</span></button>
        </form>
        <p class="form-footnote"><span class="status-dot" aria-hidden="true"></span>保護された接続</p>
    </div>
</section>
</main>
</body>
</html>