<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/output.php';
$isJson = ($_GET['format'] ?? '') === 'json';
if ($isJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
}

if (!isset($_SESSION['user_id'])) {
    if ($isJson) {
        http_response_code(401);
        echo json_encode(['error' => 'Please log in again to search.']);
        exit;
    }
    header('Location: login.php');
    exit;
}

$currentUserId = (int) $_SESSION['user_id'];
$securityToken = $isJson ? '' : securityCsrfToken();
session_write_close();

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/rate_limit.php';

$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$error = '';
$users = [];
$hasMore = false;
$searchRateLimited = false;
$searchFailed = false;

try {
if (strlen($query) > 50) {
    $error = 'Use 50 characters or fewer.';
} elseif ($query !== '') {
    if (!consumeSecurityRateLimit($conn, 'user_search', (string) $currentUserId, 60, 60)) {
        $searchRateLimited = true;
        $error = 'You are searching too quickly. Wait a minute, then try again.';
    } else {
        // Match a literal part of a username, including underscores, without SQL wildcards.
        $statement = mysqli_prepare(
            $conn,
            'SELECT id, username, avatar_path FROM users u WHERE LOCATE(LOWER(?), LOWER(username)) > 0 AND id <> ? AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = u.id) OR (b.blocker_id = u.id AND b.blocked_id = ?)) ORDER BY username, id LIMIT 51'
        );
        mysqli_stmt_bind_param($statement, 'siii', $query, $currentUserId, $currentUserId, $currentUserId);
        mysqli_stmt_execute($statement);
        $users = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
        mysqli_stmt_close($statement);
        $hasMore = count($users) > 50;
        $users = array_slice($users, 0, 50);
    }
}
} catch (Throwable $exception) {
    logSafeException($exception, 'User search');
    $searchFailed = true;
    $error = 'Search could not be completed. Please try again.';
    http_response_code(500);
}
if ($searchRateLimited) http_response_code(429);
if ($isJson) {
    if ($error !== '' && !$searchFailed) {
        http_response_code($searchRateLimited ? 429 : 422);
    }
    foreach ($users as &$user) {
        $user['avatar_path'] = safeLocalAvatarPath(is_string($user['avatar_path'] ?? null) ? $user['avatar_path'] : null);
    }
    unset($user);
    echo json_encode(['users' => $users, 'hasMore' => $hasMore, 'error' => $error]);
    exit;
}
?>
<!doctype html>
<html lang="en" data-site-theme-user="<?= $currentUserId ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="../assets/images/nexusspace-favicon.png?v=<?= filemtime(__DIR__ . '/../assets/images/nexusspace-favicon.png') ?>">
    <title>Find users · NexusSpace</title>
    <script src="../assets/js/site-theme.js?v=<?= filemtime(__DIR__ . '/../assets/js/site-theme.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <script src="../assets/js/activity.js?v=<?= filemtime(__DIR__ . '/../assets/js/activity.js') ?>" defer></script>
</head>
<body data-activity-endpoint="../activity-ping.php" data-security-csrf="<?= htmlspecialchars($securityToken, ENT_QUOTES, 'UTF-8') ?>">
    <main class="card">
        <h1>Find users</h1>
        <form class="user-search" role="search" method="get" action="search.php">
            <label class="sr-only" for="user-search">Search by username</label>
            <input id="user-search" name="q" type="search" placeholder="Search by username" value="<?= htmlspecialchars($query, ENT_QUOTES, 'UTF-8') ?>" maxlength="50" required>
            <button type="submit">Search</button>
        </form>

        <?php if ($error !== ''): ?>
            <p class="error-box" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php elseif ($query === ''): ?>
            <p>Enter all or part of a username to find someone.</p>
        <?php elseif (!$users): ?>
            <p>No users found for “<?= htmlspecialchars($query, ENT_QUOTES, 'UTF-8') ?>”. Try another username.</p>
        <?php else: ?>
            <p>Results for “<?= htmlspecialchars($query, ENT_QUOTES, 'UTF-8') ?>”:</p>
            <ul class="search-results">
                <?php foreach ($users as $user): ?>
                    <li>
                        <a href="profile.php?id=<?= (int) $user['id'] ?>">
                            <span class="mini-avatar" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr($user['username'], 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                            <span><?= htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8') ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($hasMore): ?>
                <p>Showing the first 50 matches. Enter more of the username to narrow your search.</p>
            <?php endif; ?>
        <?php endif; ?>

        <p><a href="../index.php">Back to dashboard</a></p>
    </main>
</body>
</html>
