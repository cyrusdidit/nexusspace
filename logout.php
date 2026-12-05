<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

requireSecurityCsrf();
$userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $cookieParameters = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $cookieParameters['path'],
        $cookieParameters['domain'],
        $cookieParameters['secure'],
        $cookieParameters['httponly']
    );
}

session_destroy();

if ($userId !== null) {
    try {
        require_once __DIR__ . '/includes/db_connect.php';
        $statement = mysqli_prepare($conn, "UPDATE users SET activity_state = 'offline', last_active_at = NOW() WHERE id = ?");
        mysqli_stmt_bind_param($statement, 'i', $userId);
        mysqli_stmt_execute($statement);
        mysqli_stmt_close($statement);
    } catch (Throwable $exception) {
        logSafeException($exception, 'Logout activity update');
    }
}

header('Location: index.php');
exit;
