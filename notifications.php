<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Please log in.']);
    exit;
}

$userId = (int) $_SESSION['user_id'];
require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/rate_limit.php';

try {
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !isset($_SESSION['notifications_csrf']) || !hash_equals($_SESSION['notifications_csrf'], $token)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Refresh the page and try again.']);
        exit;
    }
}

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
session_write_close();
$rateLimit = $requestMethod === 'POST' ? 60 : 30;
$rateLimitScope = $requestMethod === 'POST' ? 'notifications_action' : 'notifications_feed';
if (!consumeSecurityRateLimit($conn, $rateLimitScope, (string) $userId, $rateLimit, 60)) {
    header('Retry-After: 60');
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Notifications are temporarily limited.']);
    exit;
}

if ($requestMethod === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'read_all') {
        $statement = mysqli_prepare($conn, 'UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE recipient_id = ? AND is_read = 0');
        mysqli_stmt_bind_param($statement, 'i', $userId);
    } elseif ($action === 'read') {
        $notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$notificationId) { http_response_code(422); echo json_encode(['ok' => false, 'error' => 'Invalid notification.']); exit; }
        $statement = mysqli_prepare($conn, 'UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ? AND recipient_id = ?');
        mysqli_stmt_bind_param($statement, 'ii', $notificationId, $userId);
    } else {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'Invalid notification action.']);
        exit;
    }
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    echo json_encode(['ok' => true]);
    exit;
}

$messageFriendFilter = "(n.type <> 'message' OR EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = n.actor_id AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = n.actor_id AND reciprocal.friend_id = ?)))";
$entityExistsFilter = "(n.type <> 'message' OR EXISTS (SELECT 1 FROM messages m WHERE m.id = n.entity_id AND m.sender_id = n.actor_id AND m.receiver_id = n.recipient_id AND m.deleted_at IS NULL)) AND (n.type NOT IN ('post_comment', 'comment_reply', 'comment_pin') OR EXISTS (SELECT 1 FROM post_comments c WHERE c.id = n.entity_id AND c.post_id = n.post_id AND c.deleted_at IS NULL)) AND (n.type <> 'friend_request' OR EXISTS (SELECT 1 FROM friend_requests fr WHERE fr.id = n.entity_id AND fr.sender_id = n.actor_id AND fr.receiver_id = n.recipient_id AND fr.status = 'pending'))";
$statement = mysqli_prepare($conn, "SELECT n.id, n.type, n.entity_id, n.post_id, n.is_read, n.created_at, n.actor_id, u.username FROM notifications n JOIN users u ON u.id = n.actor_id WHERE n.recipient_id = ? AND n.type NOT IN ('post_like', 'profile_view') AND {$entityExistsFilter} AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = n.actor_id) OR (b.blocker_id = n.actor_id AND b.blocked_id = ?)) AND {$messageFriendFilter} AND (n.post_id IS NULL OR EXISTS (SELECT 1 FROM posts p WHERE p.id = n.post_id AND p.admin_removed_at IS NULL AND (p.user_id = ? OR p.visibility = 'public' OR EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = p.user_id AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = p.user_id AND reciprocal.friend_id = ?))) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = p.user_id) OR (b.blocker_id = p.user_id AND b.blocked_id = ?)))) ORDER BY n.created_at DESC, n.id DESC LIMIT 50");
mysqli_stmt_bind_param($statement, 'iiiiiiiiii', $userId, $userId, $userId, $userId, $userId, $userId, $userId, $userId, $userId, $userId);
mysqli_stmt_execute($statement);
$rows = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
mysqli_stmt_close($statement);
$labels = [
    'friend_request' => ' sent you a friend request', 'friend_accept' => ' accepted your friend request',
    'post_comment' => ' commented on your post',
    'comment_reply' => ' replied to your comment', 'comment_pin' => ' pinned your comment',
    'message' => ' sent you a message',
];
foreach ($rows as &$row) {
    $row['id'] = (int) $row['id']; $row['actor_id'] = (int) $row['actor_id']; $row['post_id'] = $row['post_id'] === null ? null : (int) $row['post_id']; $row['is_read'] = (bool) $row['is_read'];
    $row['text'] = $row['username'] . ($labels[$row['type']] ?? ' interacted with you');
    $row['url'] = match ($row['type']) {
        'message' => 'pages/messages.php?user=' . $row['actor_id'],
        'post_comment', 'comment_reply', 'comment_pin' => 'index.php#post-' . $row['post_id'],
        default => 'pages/profile.php?id=' . $row['actor_id'],
    };
}
unset($row);
$statement = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM notifications n WHERE n.recipient_id = ? AND n.is_read = 0 AND n.type NOT IN ('post_like', 'profile_view') AND {$entityExistsFilter} AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = n.actor_id) OR (b.blocker_id = n.actor_id AND b.blocked_id = ?)) AND {$messageFriendFilter} AND (n.post_id IS NULL OR EXISTS (SELECT 1 FROM posts p WHERE p.id = n.post_id AND p.admin_removed_at IS NULL AND (p.user_id = ? OR p.visibility = 'public' OR EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = p.user_id AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = p.user_id AND reciprocal.friend_id = ?))) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = p.user_id) OR (b.blocker_id = p.user_id AND b.blocked_id = ?))))");
mysqli_stmt_bind_param($statement, 'iiiiiiiiii', $userId, $userId, $userId, $userId, $userId, $userId, $userId, $userId, $userId, $userId); mysqli_stmt_execute($statement);
$unreadTotal = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total']; mysqli_stmt_close($statement);
echo json_encode(['ok' => true, 'notifications' => $rows, 'unreadTotal' => $unreadTotal]);
} catch (Throwable $exception) {
    logSafeException($exception, 'Notifications request');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Notifications are temporarily unavailable. Please try again.']);
    exit;
}
