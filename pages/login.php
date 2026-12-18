<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';

if (isset($_SESSION['user_id'])) {
    header('Location: ../index.php');
    exit;
}

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/rate_limit.php';

$error = '';
$identity = '';
$sessionExpired = !empty($_SESSION['auth_expired']);
unset($_SESSION['auth_expired']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireSecurityCsrf();
    $identity = is_string($_POST['identity'] ?? null) ? trim($_POST['identity']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $clientIp = securityRateLimitClientIp();
    $identitySubject = mb_strtolower(mb_substr($identity, 0, 255), 'UTF-8');
    if ($identitySubject === '') $identitySubject = '(empty)';
    $ipAllowed = consumeSecurityRateLimit($conn, 'login_ip', $clientIp, 50, 900);
    $identityAllowed = $ipAllowed && consumeSecurityRateLimit($conn, 'login_identity', $identitySubject, 10, 900);

    if (!$ipAllowed || !$identityAllowed) {
        http_response_code(429);
        $error = 'Too many login attempts. Wait a little while, then try again.';
    } elseif (strlen($identity) > 255 || strlen($password) > 64) {
        $error = 'Check your username, email address, and password, then try again.';
    } elseif ($identity === '' || $password === '') {
        $error = 'Enter your username or email address and password.';
    } else {
        $statement = mysqli_prepare(
            $conn,
            'SELECT id, username, password_hash FROM users WHERE username = ? OR email = ? LIMIT 1'
        );
        mysqli_stmt_bind_param($statement, 'ss', $identity, $identity);
        mysqli_stmt_execute($statement);
        $result = mysqli_stmt_get_result($statement);
        $user = mysqli_fetch_assoc($result);
        mysqli_stmt_close($statement);

        if ($user && password_verify($password, $user['password_hash'])) {
            clearSecurityRateLimit($conn, 'login_identity', $identitySubject);
            session_regenerate_id(true);
            unset($_SESSION['security_csrf']);
            $_SESSION['user_id'] = (int) $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['authenticated_at'] = time();
            $_SESSION['authenticated_last_active_at'] = time();
            unset($_SESSION['auth_expired']);

            header('Location: ../index.php');
            exit;
        }

        $error = 'Incorrect username, email address, or password.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="../assets/images/nexusspace-favicon.png?v=<?= filemtime(__DIR__ . '/../assets/images/nexusspace-favicon.png') ?>">
    <title>Log in · NexusSpace</title>
    <script src="../assets/js/site-theme.js?v=<?= filemtime(__DIR__ . '/../assets/js/site-theme.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body class="login-page">
    <main class="card login-card">
        <h1>Log in</h1>
        <p class="login-intro">Welcome back to NexusSpace.</p>

        <?php if ($sessionExpired): ?>
            <p class="settings-notice" role="status">Your session expired. Please log in again.</p>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error-box" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <form class="login-form" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(securityCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <label for="identity">Username or email address</label>
            <input id="identity" name="identity" type="text" value="<?= htmlspecialchars($identity, ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" required>

            <label for="password">Password</label>
            <input id="password" name="password" type="password" maxlength="64" autocomplete="current-password" required>

            <div class="login-submit-actions">
                <button type="submit">Log in</button>
                <a class="button button-secondary" href="register.php">Create an account</a>
            </div>
        </form>

        <nav class="login-link-actions" aria-label="Page navigation">
            <a class="button button-secondary" href="../index.php">← Back to home</a>
        </nav>
    </main>
</body>
</html>
