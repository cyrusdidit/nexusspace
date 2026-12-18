<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/rate_limit.php';

$errors = [];
$username = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireSecurityCsrf();
    $registrationAllowed = consumeSecurityRateLimit($conn, 'register_ip', securityRateLimitClientIp(), 10, 3600);
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';

    if (!$registrationAllowed) {
        http_response_code(429);
        $errors[] = 'Too many registration attempts. Wait a while, then try again.';
    }

    if (!preg_match('/^[A-Za-z0-9_]{3,35}$/', $username)) {
        $errors[] = 'Username must be 3 to 35 characters and use only letters, numbers, or underscores.';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }

    if (
        strlen($password) < 8
        || strlen($password) > 64
        || !preg_match('/[A-Z]/', $password)
        || !preg_match('/[0-9]/', $password)
        || !preg_match('/[^A-Za-z0-9]/', $password)
    ) {
        $errors[] = 'Password must be 8 to 64 characters and include an uppercase letter, number, and symbol.';
    }

    if ($password !== $confirmPassword) {
        $errors[] = 'Passwords do not match.';
    }

    if (!$errors) {
        $checkStatement = mysqli_prepare(
            $conn,
            'SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1'
        );
        mysqli_stmt_bind_param($checkStatement, 'ss', $username, $email);
        mysqli_stmt_execute($checkStatement);
        $existingUser = mysqli_stmt_get_result($checkStatement);

        if (mysqli_num_rows($existingUser) > 0) {
            $errors[] = 'That username or email address is already in use.';
        }

        mysqli_stmt_close($checkStatement);
    }

    if (!$errors) {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $insertStatement = mysqli_prepare(
            $conn,
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)'
        );
        mysqli_stmt_bind_param($insertStatement, 'sss', $username, $email, $passwordHash);

        if (mysqli_stmt_execute($insertStatement)) {
            session_regenerate_id(true);
            unset($_SESSION['security_csrf']);
            $_SESSION['user_id'] = mysqli_insert_id($conn);
            $_SESSION['username'] = $username;
            $_SESSION['authenticated_at'] = time();
            $_SESSION['authenticated_last_active_at'] = time();
            unset($_SESSION['auth_expired']);
            mysqli_stmt_close($insertStatement);

            header('Location: ../index.php');
            exit;
        }

        $errors[] = 'We could not create your account. Please try again.';
        mysqli_stmt_close($insertStatement);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="../assets/images/nexusspace-favicon.png?v=<?= filemtime(__DIR__ . '/../assets/images/nexusspace-favicon.png') ?>">
    <title>Create an account · NexusSpace</title>
    <script src="../assets/js/site-theme.js?v=<?= filemtime(__DIR__ . '/../assets/js/site-theme.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body class="login-page register-page">
    <main class="card login-card">
        <h1>Join NexusSpace</h1>
        <p class="login-intro">Create your profile and claim your corner of the internet.</p>

        <?php if ($errors): ?>
            <div class="error-box" role="alert">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form class="login-form" method="post" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(securityCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <label for="username">Username</label>
            <input id="username" name="username" type="text" value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>" minlength="3" maxlength="35" autocomplete="username" required>

            <label for="email">Email address</label>
            <input id="email" name="email" type="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" autocomplete="email" required>

            <label for="password">Password</label>
            <input id="password" name="password" type="password" minlength="8" maxlength="64" autocomplete="new-password" required>
            <small>Use 8 to 64 characters, including an uppercase letter, number, and symbol.</small>

            <label for="confirm_password">Confirm password</label>
            <input id="confirm_password" name="confirm_password" type="password" minlength="8" maxlength="64" autocomplete="new-password" required>

            <div class="login-submit-actions">
                <button type="submit">Create account</button>
            </div>
        </form>

        <nav class="login-link-actions" aria-label="Page navigation">
            <a class="button button-secondary" href="../index.php">← Back to home</a>
        </nav>
    </main>
</body>
</html>
