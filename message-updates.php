<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/output.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Please log in.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Use GET.']);
    exit;
}
$userId = (int) $_SESSION['user_id'];
session_write_close();
require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/rate_limit.php';
try {
if (!consumeSecurityRateLimit($conn, 'message_updates_user', (string) $userId, 120, 60)) {
    header('Retry-After: 60');
    http_response_code(429);
    echo json_encode(['error' => 'Message refresh is temporarily limited.']);
    exit;
}

// Use a single snapshot so counts and the incoming-message cursor agree.
mysqli_begin_transaction($conn, MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
$transactionActive = true;
try {
    $statement = mysqli_prepare($conn, 'SELECT COALESCE(MAX(m.id), 0) AS latest_id FROM messages m WHERE m.receiver_id = ? AND m.deleted_at IS NULL AND EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = m.sender_id AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = m.sender_id AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = m.sender_id) OR (b.blocker_id = m.sender_id AND b.blocked_id = ?))');
    mysqli_stmt_bind_param($statement, 'iiiii', $userId, $userId, $userId, $userId, $userId);
    mysqli_stmt_execute($statement);
    $latestId = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['latest_id'];
    mysqli_stmt_close($statement);

    $statement = mysqli_prepare($conn, 'SELECT u.id AS sender_id, u.username, u.avatar_path, COUNT(*) AS unread_count, MAX(m.id) AS latest_unread_id, (SELECT f.top_eight_position FROM friends f WHERE f.user_id = ? AND f.friend_id = u.id) AS top_eight_position FROM messages m JOIN users u ON u.id = m.sender_id WHERE m.receiver_id = ? AND m.is_read = 0 AND m.deleted_at IS NULL AND EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = u.id AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = u.id AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = u.id) OR (b.blocker_id = u.id AND b.blocked_id = ?)) GROUP BY u.id, u.username, u.avatar_path ORDER BY latest_unread_id DESC');
    mysqli_stmt_bind_param($statement, 'iiiiii', $userId, $userId, $userId, $userId, $userId, $userId);
    mysqli_stmt_execute($statement);
    $senders = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
    mysqli_stmt_close($statement);
    mysqli_commit($conn);
    $transactionActive = false;
} catch (Throwable $error) {
    if ($transactionActive) {
        try {
            mysqli_rollback($conn);
        } catch (Throwable $rollbackError) {
            logSafeException($rollbackError, 'message updates rollback');
        }
    }
    logSafeException($error, 'message updates');
    http_response_code(500);
    echo json_encode(['error' => 'Messages could not be refreshed right now.']);
    exit;
}
$totalUnread = 0;
foreach ($senders as &$sender) {
    $sender['sender_id'] = (int) $sender['sender_id'];
    $sender['avatar_path'] = safeLocalAvatarPath(is_string($sender['avatar_path'] ?? null) ? $sender['avatar_path'] : null);
    $sender['unread_count'] = (int) $sender['unread_count'];
    $sender['latest_unread_id'] = (int) $sender['latest_unread_id'];
    $sender['top_eight_position'] = $sender['top_eight_position'] === null ? null : (int) $sender['top_eight_position'];
    $totalUnread += $sender['unread_count'];
}
unset($sender);
echo json_encode(['userId' => $userId, 'latestIncomingId' => $latestId, 'totalUnread' => $totalUnread, 'senders' => $senders]);
} catch (Throwable $error) {
    logSafeException($error, 'message updates request');
    http_response_code(500);
    echo json_encode(['error' => 'Messages could not be refreshed right now.']);
}
