<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/output.php';
$isJson = ($_GET['format'] ?? '') === 'json';
header('Cache-Control: no-store');
if ($isJson) header('Content-Type: application/json; charset=utf-8');
if (!isset($_SESSION['user_id'])) {
    if ($isJson) {
        http_response_code(401);
        echo json_encode(['error' => 'Please log in again.']);
    } else {
        header('Location: login.php');
    }
    exit;
}

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/background_customization.php';
require_once __DIR__ . '/../includes/activity.php';
require_once __DIR__ . '/../includes/rate_limit.php';
$currentUserId = (int) $_SESSION['user_id'];
$_SESSION['message_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['message_token'];
session_write_close();
$backgroundSettings = readUserBackgroundSettings($conn, $currentUserId);
$messagesOwnBackground = $backgroundSettings['messages'];
$messagesBackground = resolveUserBackground($backgroundSettings, 'messages');
$messagesBackgroundColor = $messagesBackground['color_value'];
$messagesBackgroundImagePath = $messagesBackground['image_path'];
$messagesBackgroundImageUrl = $messagesBackgroundImagePath ? '../' . $messagesBackgroundImagePath : '';
$messagesBackgroundType = $messagesBackground['background_type'] === 'image' && $messagesBackgroundImageUrl !== '' ? 'image' : 'color';
$messagesBackgroundImageCss = $messagesBackgroundType === 'image' ? 'url("' . $messagesBackgroundImageUrl . '")' : 'none';
$messagesBackgroundFit = $messagesBackground['image_fit'];
$messagesBackgroundBlur = $messagesBackground['image_blur'];
$messagesBackgroundSize = $messagesBackgroundFit === 'tile' ? 'auto' : $messagesBackgroundFit;
$messagesBackgroundRepeat = $messagesBackgroundFit === 'tile' ? 'repeat' : 'no-repeat';
$messagesSavedBackgroundType = $messagesBackgroundType;

function conversationListTimestamp(?string $value): string
{
    if (!$value) return '';
    $date = new DateTimeImmutable($value);
    $today = new DateTimeImmutable('today');
    if ($date->format('Y-m-d') === $today->format('Y-m-d')) return $date->format('H:i');
    if ($date->format('Y') === $today->format('Y')) return $date->format('M j');
    return $date->format('M j, Y');
}

function conversationMessageTime(string $value): string
{
    return (new DateTimeImmutable($value))->format('g:i A');
}

function conversationDateLabel(string $value): string
{
    $date = new DateTimeImmutable($value);
    $today = new DateTimeImmutable('today');
    if ($date->format('Y-m-d') === $today->format('Y-m-d')) return 'Today';
    if ($date->format('Y-m-d') === $today->modify('-1 day')->format('Y-m-d')) return 'Yesterday';
    return $date->format($date->format('Y') === $today->format('Y') ? 'F j' : 'F j, Y');
}

$statement = mysqli_prepare($conn, 'SELECT username, avatar_path FROM users WHERE id = ? LIMIT 1');
mysqli_stmt_bind_param($statement, 'i', $currentUserId);
mysqli_stmt_execute($statement);
$viewer = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: ['username' => 'You', 'avatar_path' => ''];
mysqli_stmt_close($statement);

$selectedId = filter_var($_GET['user'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$statement = mysqli_prepare($conn, 'SELECT u.id, u.username, u.avatar_path, u.status_text, u.custom_status_audience, u.activity_state, u.last_active_at, TIMESTAMPDIFF(SECOND, u.last_active_at, NOW()) AS activity_age_seconds, (SELECT f.nickname FROM friends f WHERE f.user_id = ? AND f.friend_id = u.id LIMIT 1) AS nickname, (SELECT f.messages_pinned_at FROM friends f WHERE f.user_id = ? AND f.friend_id = u.id LIMIT 1) AS messages_pinned_at, latest_message.sender_id AS last_sender_id, latest_message.content AS last_message, latest_message.created_at AS last_message_at, (SELECT COUNT(*) FROM messages unread WHERE unread.sender_id = u.id AND unread.receiver_id = ? AND unread.is_read = 0 AND unread.deleted_at IS NULL) AS unread_count FROM users u LEFT JOIN messages latest_message ON latest_message.id = (SELECT m.id FROM messages m WHERE ((m.sender_id = ? AND m.receiver_id = u.id) OR (m.receiver_id = ? AND m.sender_id = u.id)) AND m.deleted_at IS NULL ORDER BY m.id DESC LIMIT 1) WHERE u.id <> ? AND EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = u.id AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = u.id AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = u.id) OR (b.blocker_id = u.id AND b.blocked_id = ?)) ORDER BY messages_pinned_at IS NULL, messages_pinned_at, latest_message.created_at IS NULL, latest_message.created_at DESC, u.username, u.id');
mysqli_stmt_bind_param($statement, 'iiiiiiiiii', $currentUserId, $currentUserId, $currentUserId, $currentUserId, $currentUserId, $currentUserId, $currentUserId, $currentUserId, $currentUserId, $currentUserId);
mysqli_stmt_execute($statement);
$friends = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
mysqli_stmt_close($statement);
foreach ($friends as &$friend) {
    $friend['activity_state'] = resolvedActivityState($friend['activity_state'] ?? null, $friend['last_active_at'] ?? null, isset($friend['activity_age_seconds']) ? (int) $friend['activity_age_seconds'] : null);
}
unset($friend);
$messagePinnedFriendCount = count(array_filter($friends, static fn (array $friend): bool => $friend['messages_pinned_at'] !== null));
$messagePinNotice = match ($_GET['friend_pin'] ?? '') {
    'updated' => 'Messages friend pins updated.',
    'limit' => 'You can pin up to 3 friends in Messages. Unpin one before adding another.',
    'invalid' => 'That friend is no longer available to pin.',
    'error' => 'Could not update Messages friend pins. Please try again.',
    default => '',
};
$selectedFriend = null;
foreach ($friends as $friend) {
    if ((int) $friend['id'] === $selectedId) $selectedFriend = $friend;
}
$error = '';
$appearanceError = '';
$appearancePanelOpen = isset($_GET['customize']);
$backgroundSourceLabels = [
    'profile_cover' => 'Profile cover',
    'profile_posts' => 'Profile posts',
    'dashboard_feed' => 'Dashboard feed',
    'dashboard_header' => 'Dashboard name banner',
];
$copiedSource = is_string($_GET['appearance_copied'] ?? null) ? $_GET['appearance_copied'] : '';
$appearanceNotice = '';
if (isset($_GET['appearance_saved'])) {
    $appearanceNotice = 'Background saved.';
} elseif (isset($_GET['appearance_image_removed'])) {
    $appearanceNotice = 'Background image removed. Your color was kept.';
} elseif (isset($_GET['appearance_reset'])) {
    $appearanceNotice = 'Settings reset, no going back now!';
} elseif (isset($backgroundSourceLabels[$copiedSource])) {
    $appearanceNotice = 'Settings copied from ' . $backgroundSourceLabels[$copiedSource] . '.';
}
$content = '';
if (isset($_GET['user']) && !$selectedFriend) {
    http_response_code(403);
    $error = 'Choose someone from your friends list to message them.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['token'] ?? '';
    $action = !array_key_exists('action', $_POST)
        ? ''
        : (is_string($_POST['action']) ? $_POST['action'] : '__invalid__');
    if (!is_string($submittedToken) || !hash_equals($token, $submittedToken)) {
        http_response_code(403);
        if (in_array($action, ['copy_messages_background', 'update_messages_background', 'remove_messages_background_image', 'reset_messages_background'], true)) {
            $appearancePanelOpen = true;
            $appearanceError = 'Refresh the page and try again.';
        } else {
            $error = 'Could not send. Refresh the page and choose a friend.';
        }
    } elseif ($action === 'toggle_message_friend_pin') {
        $friendId = filter_var($_POST['friend_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        if (!$friendId || $friendId === $currentUserId) {
            http_response_code(422);
            $error = 'Choose a valid friend to pin.';
        } else {
            mysqli_begin_transaction($conn);
            try {
                $lock = mysqli_prepare($conn, 'SELECT id FROM users WHERE id = ? FOR UPDATE');
                mysqli_stmt_bind_param($lock, 'i', $currentUserId);
                mysqli_stmt_execute($lock);
                $accountExists = mysqli_fetch_assoc(mysqli_stmt_get_result($lock)) !== null;
                mysqli_stmt_close($lock);

                $friendship = mysqli_prepare($conn, 'SELECT f.messages_pinned_at FROM friends f WHERE f.user_id = ? AND f.friend_id = ? AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = ? AND reciprocal.friend_id = ?) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = ?) OR (b.blocker_id = ? AND b.blocked_id = ?)) LIMIT 1');
                mysqli_stmt_bind_param($friendship, 'iiiiiiii', $currentUserId, $friendId, $friendId, $currentUserId, $currentUserId, $friendId, $friendId, $currentUserId);
                mysqli_stmt_execute($friendship);
                $friendshipRow = mysqli_fetch_assoc(mysqli_stmt_get_result($friendship));
                mysqli_stmt_close($friendship);

                if (!$accountExists || !$friendshipRow) {
                    mysqli_rollback($conn);
                    header('Location: messages.php?friend_pin=invalid');
                    exit;
                }

                if ($friendshipRow['messages_pinned_at'] !== null) {
                    $update = mysqli_prepare($conn, 'UPDATE friends SET messages_pinned_at = NULL WHERE user_id = ? AND friend_id = ?');
                    mysqli_stmt_bind_param($update, 'ii', $currentUserId, $friendId);
                    mysqli_stmt_execute($update);
                    mysqli_stmt_close($update);
                } else {
                    $count = mysqli_prepare($conn, 'SELECT COUNT(*) AS pin_count FROM friends WHERE user_id = ? AND messages_pinned_at IS NOT NULL');
                    mysqli_stmt_bind_param($count, 'i', $currentUserId);
                    mysqli_stmt_execute($count);
                    $pinCount = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($count))['pin_count'] ?? 0);
                    mysqli_stmt_close($count);
                    if ($pinCount >= 3) {
                        mysqli_rollback($conn);
                        header('Location: messages.php?friend_pin=limit');
                        exit;
                    }
                    $update = mysqli_prepare($conn, 'UPDATE friends SET messages_pinned_at = UTC_TIMESTAMP(6) WHERE user_id = ? AND friend_id = ? AND messages_pinned_at IS NULL');
                    mysqli_stmt_bind_param($update, 'ii', $currentUserId, $friendId);
                    mysqli_stmt_execute($update);
                    mysqli_stmt_close($update);
                }
                mysqli_commit($conn);
            } catch (Throwable $exception) {
                try {
                    mysqli_rollback($conn);
                } catch (Throwable $rollbackException) {
                    logSafeException($rollbackException, 'Messages friend pin rollback');
                }
                logSafeException($exception, 'Messages friend pin update');
                header('Location: messages.php?friend_pin=error');
                exit;
            }
            header('Location: messages.php?friend_pin=updated');
            exit;
        }
    } elseif (in_array($action, ['typing', 'stop_typing'], true)) {
        $clientKey = is_string($_POST['typing_client_key'] ?? null) ? $_POST['typing_client_key'] : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $clientKey)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Invalid typing request.']);
            exit;
        }
        if (!$selectedFriend) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Choose a current friend to message.']);
            exit;
        }
        try {
        if ($action === 'typing') {
            if (!consumeSecurityRateLimit($conn, 'typing_update', (string) $currentUserId, 90, 60)) {
                http_response_code(429);
                echo json_encode(['ok' => false, 'error' => 'Typing updates are temporarily limited.']);
                exit;
            }
            $statement = mysqli_prepare($conn, 'INSERT INTO message_typing (sender_id, receiver_id, client_key, updated_at) SELECT ?, ?, ?, UTC_TIMESTAMP(6) WHERE EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = ? AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = ? AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = ?) OR (b.blocker_id = ? AND b.blocked_id = ?)) ON DUPLICATE KEY UPDATE updated_at = UTC_TIMESTAMP(6)');
            mysqli_stmt_bind_param($statement, 'iisiiiiiiii', $currentUserId, $selectedId, $clientKey, $currentUserId, $selectedId, $selectedId, $currentUserId, $currentUserId, $selectedId, $selectedId, $currentUserId);
            mysqli_stmt_execute($statement);
            $typingSaved = mysqli_stmt_affected_rows($statement) > 0;
            mysqli_stmt_close($statement);
            if (!$typingSaved) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Choose a current friend to message.']);
                exit;
            }
            if (random_int(1, 100) === 1) {
                mysqli_query($conn, 'DELETE FROM message_typing WHERE updated_at < UTC_TIMESTAMP(6) - INTERVAL 1 DAY ORDER BY updated_at ASC LIMIT 500');
            }
        } else {
            $statement = mysqli_prepare($conn, 'DELETE FROM message_typing WHERE sender_id = ? AND receiver_id = ? AND client_key = ? AND EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = ? AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = ? AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = ?) OR (b.blocker_id = ? AND b.blocked_id = ?))');
            mysqli_stmt_bind_param($statement, 'iisiiiiiiii', $currentUserId, $selectedId, $clientKey, $currentUserId, $selectedId, $selectedId, $currentUserId, $currentUserId, $selectedId, $selectedId, $currentUserId);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
        }
        } catch (Throwable $exception) {
            logSafeException($exception, 'Message typing update');
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Typing status could not be updated. Please try again.']);
            exit;
        }
        echo json_encode(['ok' => true]);
        exit;
    } elseif ($action === 'copy_messages_background') {
        $appearancePanelOpen = true;
        $sourceRegion = is_string($_POST['source_region'] ?? null) ? $_POST['source_region'] : '';
        if (!isset($backgroundSourceLabels[$sourceRegion])) {
            http_response_code(422);
            $appearanceError = 'Choose a section to copy settings from.';
        } else {
            $sourceBackground = resolveUserBackground($backgroundSettings, $sourceRegion);
            $previousImagePath = $messagesOwnBackground['image_path'];
            $copiedImagePath = null;
            try {
                $copiedImagePath = duplicateUserBackgroundImage($sourceBackground['image_path'], $currentUserId);
                $copiedType = $sourceBackground['background_type'] === 'image' && $copiedImagePath !== null ? 'image' : 'color';
                saveUserBackgroundSetting(
                    $conn,
                    $currentUserId,
                    'messages',
                    $copiedType,
                    $sourceBackground['color_value'],
                    $copiedImagePath,
                    null,
                    $sourceBackground['image_fit'],
                    $sourceBackground['image_blur']
                );
                if ($previousImagePath !== $copiedImagePath) {
                    deleteUserBackgroundImageIfUnused($conn, $previousImagePath, $currentUserId);
                }
                $redirect = 'messages.php?customize=1&appearance_copied=' . rawurlencode($sourceRegion);
                if ($selectedId) $redirect .= '&user=' . $selectedId;
                header('Location: ' . $redirect);
                exit;
            } catch (InvalidArgumentException | RuntimeException $exception) {
                if ($copiedImagePath !== null) deleteUserBackgroundImage($copiedImagePath, $currentUserId);
                http_response_code($exception instanceof mysqli_sql_exception ? 500 : 422);
                $appearanceError = safeUserFacingError($exception, 'The Messages background could not be copied. Please try again.', 'Messages background copy');
            }
        }
    } elseif ($action === 'update_messages_background') {
        $appearancePanelOpen = true;
        $submittedType = is_string($_POST['background_type'] ?? null) ? $_POST['background_type'] : '';
        $submittedColor = is_string($_POST['background_color'] ?? null) ? strtolower($_POST['background_color']) : '';
        $submittedFit = is_string($_POST['image_fit'] ?? null) ? $_POST['image_fit'] : '';
        $submittedBlur = filter_var($_POST['image_blur'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 20]]);
        $messagesBackgroundType = $submittedType;
        if (!in_array($submittedType, ['color', 'image'], true)) {
            http_response_code(422);
            $appearanceError = 'Choose a background type.';
        } elseif ($submittedType === 'color' && !preg_match('/^#[0-9a-f]{6}$/', $submittedColor)) {
            http_response_code(422);
            $appearanceError = 'Choose a valid background color.';
        } elseif (!in_array($submittedFit, USER_BACKGROUND_IMAGE_FITS, true) || $submittedBlur === false) {
            http_response_code(422);
            $appearanceError = 'Choose valid image display settings.';
        } else {
            $previousImagePath = $messagesOwnBackground['image_path'];
            $savedImagePath = $previousImagePath;
            $savedColor = $messagesOwnBackground['color_value'];
            try {
                if ($submittedType === 'image') {
                    $upload = is_array($_FILES['background_image'] ?? null) ? $_FILES['background_image'] : ['error' => UPLOAD_ERR_NO_FILE];
                    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                        $savedImagePath = storeUserBackgroundImage($conn, $upload, $currentUserId);
                    } elseif (!$savedImagePath) {
                        throw new InvalidArgumentException('Choose an image to upload.');
                    }
                    saveUserBackgroundSetting($conn, $currentUserId, 'messages', 'image', $savedColor, $savedImagePath, null, $submittedFit, $submittedBlur);
                } else {
                    saveUserBackgroundSetting($conn, $currentUserId, 'messages', 'color', $submittedColor, $savedImagePath, null, $submittedFit, $submittedBlur);
                }
                if ($previousImagePath && $savedImagePath !== $previousImagePath) {
                    deleteUserBackgroundImageIfUnused($conn, $previousImagePath, $currentUserId);
                }
                $redirect = 'messages.php?customize=1&appearance_saved=1';
                if ($selectedId) $redirect .= '&user=' . $selectedId;
                header('Location: ' . $redirect);
                exit;
            } catch (InvalidArgumentException | RuntimeException $exception) {
                if ($savedImagePath && $savedImagePath !== $previousImagePath) deleteUserBackgroundImage($savedImagePath, $currentUserId);
                http_response_code($exception instanceof mysqli_sql_exception ? 500 : ($exception instanceof SecurityRateLimitException ? 429 : 422));
                $appearanceError = safeUserFacingError($exception, 'The Messages background could not be saved. Please try again.', 'Messages background update');
            }
        }
    } elseif ($action === 'remove_messages_background_image') {
        $appearancePanelOpen = true;
        $previousImagePath = $messagesOwnBackground['image_path'];
        saveUserBackgroundSetting(
            $conn,
            $currentUserId,
            'messages',
            'color',
            $messagesOwnBackground['color_value'],
            null,
            null,
            $messagesOwnBackground['image_fit'],
            $messagesOwnBackground['image_blur']
        );
        deleteUserBackgroundImageIfUnused($conn, $previousImagePath, $currentUserId);
        $redirect = 'messages.php?customize=1&appearance_image_removed=1';
        if ($selectedId) $redirect .= '&user=' . $selectedId;
        header('Location: ' . $redirect);
        exit;
    } elseif ($action === 'reset_messages_background') {
        $previousImagePath = $messagesOwnBackground['image_path'];
        saveUserBackgroundSetting($conn, $currentUserId, 'messages', 'color', USER_BACKGROUND_DEFAULTS['messages'], null, null, 'cover');
        deleteUserBackgroundImageIfUnused($conn, $previousImagePath, $currentUserId);
        $redirect = 'messages.php?customize=1&appearance_reset=1';
        if ($selectedId) $redirect .= '&user=' . $selectedId;
        header('Location: ' . $redirect);
        exit;
    } elseif (!$selectedFriend) {
        http_response_code(403);
        $error = 'Could not send. Refresh the page and choose a friend.';
    } elseif ($action === 'update_nickname') {
        $nickname = is_string($_POST['nickname'] ?? null) ? trim($_POST['nickname']) : '';
        $nickname = preg_replace('/\s+/u', ' ', $nickname) ?? '';
        if (!mb_check_encoding($nickname, 'UTF-8') || mb_strlen($nickname, 'UTF-8') > 50) {
            http_response_code(422);
            $error = 'Use 50 characters or fewer.';
        } else {
            try {
                $statement = mysqli_prepare($conn, "UPDATE friends f JOIN friends reciprocal ON reciprocal.user_id = f.friend_id AND reciprocal.friend_id = f.user_id SET f.nickname = NULLIF(?, '') WHERE f.user_id = ? AND f.friend_id = ? AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = ?) OR (b.blocker_id = ? AND b.blocked_id = ?))");
                mysqli_stmt_bind_param($statement, 'siiiiii', $nickname, $currentUserId, $selectedId, $currentUserId, $selectedId, $selectedId, $currentUserId);
                mysqli_stmt_execute($statement);
                mysqli_stmt_close($statement);
                $displayName = $nickname !== '' ? $nickname : $selectedFriend['username'];
                if ($isJson) {
                    echo json_encode(['ok' => true, 'nickname' => $nickname, 'displayName' => $displayName, 'username' => $selectedFriend['username']]);
                    exit;
                }
                header('Location: messages.php?user=' . $selectedId);
                exit;
            } catch (Throwable $exception) {
                logSafeException($exception, 'Message nickname update');
                http_response_code(500);
                $error = 'The nickname could not be updated. Please try again.';
            }
        }
    } elseif ($action === 'edit_message') {
        $messageId = filter_var($_POST['message_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $messageContent = is_string($_POST['content'] ?? null) ? trim($_POST['content']) : '';
        $length = preg_match_all('/./us', $messageContent);
        if (!$messageId || $messageContent === '' || $length === false || $length > 2000) {
            http_response_code(422);
            $error = 'Enter a message between 1 and 2000 characters.';
        } else {
            try {
                $statement = mysqli_prepare($conn, 'UPDATE messages SET content = ?, edited_at = NOW(6) WHERE id = ? AND sender_id = ? AND receiver_id = ? AND deleted_at IS NULL AND EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = ? AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = ? AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = ?) OR (b.blocker_id = ? AND b.blocked_id = ?))');
                mysqli_stmt_bind_param($statement, 'siiiiiiiiiii', $messageContent, $messageId, $currentUserId, $selectedId, $currentUserId, $selectedId, $selectedId, $currentUserId, $currentUserId, $selectedId, $selectedId, $currentUserId);
                mysqli_stmt_execute($statement);
                $updated = mysqli_stmt_affected_rows($statement);
                mysqli_stmt_close($statement);
                if ($updated !== 1) {
                    http_response_code(404);
                    $error = 'That message could not be edited.';
                } elseif ($isJson) {
                    echo json_encode(['ok' => true, 'messageId' => $messageId, 'content' => $messageContent, 'edited' => true]);
                    exit;
                } else {
                    header('Location: messages.php?user=' . $selectedId);
                    exit;
                }
            } catch (Throwable $exception) {
                logSafeException($exception, 'Message edit');
                http_response_code(500);
                $error = 'That message could not be edited. Please try again.';
            }
        }
    } elseif ($action === 'delete_message') {
        $messageId = filter_var($_POST['message_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        if (!$messageId) {
            http_response_code(422);
            $error = 'Choose a valid message.';
        } else {
            $deleted = 0;
            $deleteFailed = false;
            try {
                mysqli_begin_transaction($conn);
                $statement = mysqli_prepare($conn, 'UPDATE messages SET deleted_at = NOW(6) WHERE id = ? AND sender_id = ? AND receiver_id = ? AND deleted_at IS NULL AND EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = ? AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = ? AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = ?) OR (b.blocker_id = ? AND b.blocked_id = ?))');
                mysqli_stmt_bind_param($statement, 'iiiiiiiiiii', $messageId, $currentUserId, $selectedId, $currentUserId, $selectedId, $selectedId, $currentUserId, $currentUserId, $selectedId, $selectedId, $currentUserId);
                mysqli_stmt_execute($statement);
                $deleted = mysqli_stmt_affected_rows($statement);
                mysqli_stmt_close($statement);
                if ($deleted === 1) removeNotification($conn, $selectedId, 'message:' . $messageId);
                mysqli_commit($conn);
            } catch (Throwable $exception) {
                try {
                    mysqli_rollback($conn);
                } catch (Throwable $rollbackException) {
                    logSafeException($rollbackException, 'Message delete rollback');
                }
                logSafeException($exception, 'Message delete');
                http_response_code(500);
                $error = 'That message could not be deleted. Please try again.';
                $deleteFailed = true;
            }
            if (!$deleteFailed && $deleted !== 1) {
                http_response_code(404);
                $error = 'That message could not be deleted.';
            } elseif (!$deleteFailed && $isJson) {
                echo json_encode(['ok' => true, 'messageId' => $messageId, 'deleted' => true]);
                exit;
            } elseif (!$deleteFailed) {
                header('Location: messages.php?user=' . $selectedId);
                exit;
            }
        }
    } elseif (($_POST['action'] ?? '') === 'read') {
        $first = filter_var($_POST['first'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $last = filter_var($_POST['last'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$first || !$last || $last < $first) {
            http_response_code(422);
            $error = 'Invalid message range.';
        } else {
            try {
                mysqli_begin_transaction($conn);
                $statement = mysqli_prepare($conn, 'UPDATE messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ? AND id BETWEEN ? AND ? AND deleted_at IS NULL AND EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = ? AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = ? AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = ?) OR (b.blocker_id = ? AND b.blocked_id = ?))');
                mysqli_stmt_bind_param($statement, 'iiiiiiiiiiii', $selectedId, $currentUserId, $first, $last, $currentUserId, $selectedId, $selectedId, $currentUserId, $currentUserId, $selectedId, $selectedId, $currentUserId);
                mysqli_stmt_execute($statement);
                mysqli_stmt_close($statement);
                markMessageNotificationsRead($conn, $currentUserId, $selectedId, (int) $first, (int) $last);
                mysqli_commit($conn);
                if ($isJson) { echo json_encode(['ok' => true]); exit; }
            } catch (Throwable $exception) {
                try {
                    mysqli_rollback($conn);
                } catch (Throwable $rollbackException) {
                    logSafeException($rollbackException, 'Message read rollback');
                }
                logSafeException($exception, 'Message read update');
                http_response_code(500);
                $error = 'Messages could not be marked as read. Please try again.';
            }
        }
    } elseif ($action === '') {
        $content = is_string($_POST['content'] ?? null) ? trim($_POST['content']) : '';
        $length = preg_match_all('/./us', $content);
        if ($content === '' || $length === false || $length > 2000) {
            http_response_code(422);
            $error = 'Enter a message between 1 and 2000 characters.';
        } elseif (!consumeSecurityRateLimit($conn, 'message_sender', (string) $currentUserId, 40, 600)) {
            http_response_code(429);
            $error = 'You have sent a lot of messages recently. Wait a little while, then try again.';
        } else {
            try {
                mysqli_begin_transaction($conn);
                $statement = mysqli_prepare($conn, 'INSERT INTO messages (sender_id, receiver_id, content) SELECT ?, ?, ? WHERE EXISTS (SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = ? AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = ? AND reciprocal.friend_id = ?)) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = ?) OR (b.blocker_id = ? AND b.blocked_id = ?))');
                mysqli_stmt_bind_param($statement, 'iisiiiiiiii', $currentUserId, $selectedId, $content, $currentUserId, $selectedId, $selectedId, $currentUserId, $currentUserId, $selectedId, $selectedId, $currentUserId);
                mysqli_stmt_execute($statement);
                $messageSent = mysqli_stmt_affected_rows($statement) === 1;
                $newMessageId = (int) mysqli_insert_id($conn);
                mysqli_stmt_close($statement);
                if (!$messageSent) {
                    mysqli_rollback($conn);
                    http_response_code(403);
                    $error = 'You can only message a current friend.';
                } else {
                    $typingClientKey = is_string($_POST['typing_client_key'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $_POST['typing_client_key']) ? $_POST['typing_client_key'] : '';
                    if ($typingClientKey !== '') {
                        $clearTyping = mysqli_prepare($conn, 'DELETE FROM message_typing WHERE sender_id = ? AND receiver_id = ? AND client_key = ?');
                        mysqli_stmt_bind_param($clearTyping, 'iis', $currentUserId, $selectedId, $typingClientKey);
                        mysqli_stmt_execute($clearTyping);
                        mysqli_stmt_close($clearTyping);
                    }
                    createNotification($conn, $selectedId, $currentUserId, 'message', $newMessageId, null, 'message:' . $newMessageId);
                    mysqli_commit($conn);
                    if ($isJson) {
                        echo json_encode(['ok' => true]);
                        exit;
                    }
                    header('Location: messages.php?user=' . $selectedId);
                    exit;
                }
            } catch (Throwable $exception) {
                try {
                    mysqli_rollback($conn);
                } catch (Throwable $rollbackException) {
                    logSafeException($rollbackException, 'message send rollback');
                }
                logSafeException($exception, 'message send');
                http_response_code(500);
                $error = 'Your message could not be sent. Please try again.';
            }
        }
    } else {
        http_response_code(422);
        $error = 'Choose a valid Messages action.';
    }
}

$messages = [];
$lastReadOutgoingId = 0;
$before = filter_var($_GET['before'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$after = filter_var($_GET['after'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$changesAfter = is_string($_GET['changes_after'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $_GET['changes_after']) ? $_GET['changes_after'] : '';
$statement = mysqli_prepare($conn, "SELECT DATE_FORMAT(NOW(6), '%Y-%m-%d %H:%i:%s.%f') AS poll_time");
mysqli_stmt_execute($statement);
$messageChangeCursor = mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['poll_time'];
mysqli_stmt_close($statement);
$messageChanges = [];
$hasOlder = false;
$isFriendTyping = false;
if ($selectedFriend && $error === '') {
    $sql = 'SELECT id, sender_id, content, created_at, is_read, edited_at FROM messages WHERE ((sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?)) AND deleted_at IS NULL';
    if ($after) {
        $sql .= ' AND id > ? ORDER BY id ASC LIMIT 100';
        $boundary = $after;
    } else {
        $sql .= ' AND id < ? ORDER BY id DESC LIMIT 101';
        $boundary = $before ?: PHP_INT_MAX;
    }
    $statement = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($statement, 'iiiii', $currentUserId, $selectedId, $selectedId, $currentUserId, $boundary);
    mysqli_stmt_execute($statement);
    $messages = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
    mysqli_stmt_close($statement);

    if ($changesAfter !== '') {
        $statement = mysqli_prepare($conn, 'SELECT id, content, edited_at, deleted_at FROM messages WHERE ((sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?)) AND updated_at > ? AND updated_at <= ? ORDER BY updated_at, id');
        mysqli_stmt_bind_param($statement, 'iiiiss', $currentUserId, $selectedId, $selectedId, $currentUserId, $changesAfter, $messageChangeCursor);
        mysqli_stmt_execute($statement);
        $messageChanges = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
        mysqli_stmt_close($statement);
    }
    if (!$after) {
        $hasOlder = count($messages) > 100;
        $messages = array_reverse(array_slice($messages, 0, 100));
    }
    $statement = mysqli_prepare($conn, 'SELECT COALESCE(MAX(id), 0) AS last_read_id FROM messages WHERE sender_id = ? AND receiver_id = ? AND is_read = 1 AND deleted_at IS NULL');
    mysqli_stmt_bind_param($statement, 'ii', $currentUserId, $selectedId);
    mysqli_stmt_execute($statement);
    $lastReadOutgoingId = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['last_read_id'] ?? 0);
    mysqli_stmt_close($statement);
    $statement = mysqli_prepare($conn, 'SELECT EXISTS (SELECT 1 FROM message_typing WHERE sender_id = ? AND receiver_id = ? AND updated_at >= UTC_TIMESTAMP(6) - INTERVAL 6 SECOND) AS is_typing');
    mysqli_stmt_bind_param($statement, 'ii', $selectedId, $currentUserId);
    mysqli_stmt_execute($statement);
    $isFriendTyping = (bool) (mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['is_typing'] ?? false);
    mysqli_stmt_close($statement);
}
if ($isJson) {
    $friendActivity = array_map(
        static fn (array $friend): array => ['id' => (int) $friend['id'], 'state' => $friend['activity_state']],
        $friends
    );
    if ($selectedFriend) {
        $selectedFriend['avatar_path'] = safeLocalAvatarPath(is_string($selectedFriend['avatar_path'] ?? null) ? $selectedFriend['avatar_path'] : null);
    }
    echo json_encode(['messages' => $messages, 'messageChanges' => $messageChanges, 'messageChangeCursor' => $messageChangeCursor, 'error' => $error, 'friend' => $selectedFriend, 'friendActivity' => $friendActivity, 'viewerId' => $currentUserId, 'lastReadOutgoingId' => $lastReadOutgoingId, 'token' => $token, 'typing' => $isFriendTyping]);
    exit;
}
$sharedLinks = [];
$mutualFriends = [];
if ($selectedFriend) {
    $statement = mysqli_prepare($conn, "SELECT content FROM messages WHERE ((sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?)) AND deleted_at IS NULL AND (content LIKE '%http://%' OR content LIKE '%https://%') ORDER BY id DESC");
    mysqli_stmt_bind_param($statement, 'iiii', $currentUserId, $selectedId, $selectedId, $currentUserId);
    mysqli_stmt_execute($statement);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC) as $linkMessage) {
        if (!preg_match_all('~https?://[^\s<>\x22\x27]+~iu', $linkMessage['content'], $matches)) continue;
        foreach ($matches[0] as $url) {
            $url = rtrim($url, '.,!?;:)]}');
            if (filter_var($url, FILTER_VALIDATE_URL)) $sharedLinks[$url] = $url;
        }
    }
    mysqli_stmt_close($statement);
    $sharedLinks = array_values($sharedLinks);

    $statement = mysqli_prepare($conn, 'SELECT u.id, u.username, u.avatar_path FROM friends viewer_friend JOIN friends selected_friend ON selected_friend.friend_id = viewer_friend.friend_id AND selected_friend.user_id = ? JOIN users u ON u.id = viewer_friend.friend_id WHERE viewer_friend.user_id = ? AND viewer_friend.friend_id NOT IN (?, ?) AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = u.id) OR (b.blocker_id = u.id AND b.blocked_id = ?)) ORDER BY u.username, u.id');
    mysqli_stmt_bind_param($statement, 'iiiiii', $selectedId, $currentUserId, $currentUserId, $selectedId, $currentUserId, $currentUserId);
    mysqli_stmt_execute($statement);
    $mutualFriends = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
    mysqli_stmt_close($statement);
}
$selectedAvatar = '';
$selectedInitial = '';
$selectedDisplayName = '';
$activityLabel = '';
$viewerAvatar = safeLocalAvatarPath(is_string($viewer['avatar_path'] ?? null) ? $viewer['avatar_path'] : null, '../');
$viewerInitial = mb_strtoupper(mb_substr($viewer['username'], 0, 1));
if ($selectedFriend) {
    $selectedDisplayName = trim($selectedFriend['nickname'] ?? '') ?: $selectedFriend['username'];
    $selectedAvatar = safeLocalAvatarPath(is_string($selectedFriend['avatar_path'] ?? null) ? $selectedFriend['avatar_path'] : null, '../');
    $selectedInitial = mb_strtoupper(mb_substr($selectedFriend['username'], 0, 1));
    $activityLabel = activityStatusLabel($selectedFriend['activity_state'] ?? 'offline', $selectedFriend['last_active_at'] ?? null);
}
?>
<!doctype html>
<html lang="en" data-site-theme-user="<?= $currentUserId ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="../assets/images/nexusspace-favicon.png?v=<?= filemtime(__DIR__ . '/../assets/images/nexusspace-favicon.png') ?>">
    <title>Messages &middot; NexusSpace</title>
    <script src="../assets/js/site-theme.js?v=<?= filemtime(__DIR__ . '/../assets/js/site-theme.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <script src="../assets/js/activity.js?v=<?= filemtime(__DIR__ . '/../assets/js/activity.js') ?>" defer></script>
    <script src="../assets/js/messages.js?v=<?= filemtime(__DIR__ . '/../assets/js/messages.js') ?>" defer></script>
</head>
<body class="messages-body" data-activity-endpoint="../activity-ping.php" data-security-csrf="<?= htmlspecialchars(securityCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
    <main class="messages-page<?= $selectedFriend ? ' has-selected-conversation' : '' ?>" data-messages-page>
        <section class="messages-sidebar" aria-label="Messages navigation">
            <header class="messages-sidebar-header">
                <a class="messages-dashboard-link" href="../index.php" aria-label="Back to dashboard" title="Back to dashboard"><img src="../assets/images/nexusspace-favicon.png?v=<?= filemtime(__DIR__ . '/../assets/images/nexusspace-favicon.png') ?>" alt="" width="24" height="24"></a>
                <h1>Messages</h1>
            </header>
            <div class="conversation-search">
                <label class="sr-only" for="conversation-search-input">Search friends</label>
                <input id="conversation-search-input" type="search" placeholder="Search friends" autocomplete="off" data-conversation-search>
            </div>
            <aside class="conversation-list" aria-label="Choose a friend">
                <?php if ($messagePinNotice !== ''): ?><p class="message-friend-pin-notice" role="status"><?= htmlspecialchars($messagePinNotice, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                <?php if (!$friends): ?><p data-conversation-list-empty>Add a friend to start chatting.</p><?php endif; ?>
                <?php foreach ($friends as $friend): ?>
                    <?php
                    $friendAvatar = safeLocalAvatarPath(is_string($friend['avatar_path'] ?? null) ? $friend['avatar_path'] : null, '../');
                    $friendInitial = mb_strtoupper(mb_substr($friend['username'], 0, 1));
                    $friendDisplayName = trim($friend['nickname'] ?? '') ?: $friend['username'];
                    $hasConversation = $friend['last_message_at'] !== null;
                    ?>
                    <div class="conversation-list-row<?= $friend['messages_pinned_at'] !== null ? ' is-message-pinned' : '' ?>">
                    <a class="conversation-list-item" href="messages.php?user=<?= (int) $friend['id'] ?>" data-conversation-friend data-friend-name="<?= htmlspecialchars($friendDisplayName . ' ' . $friend['username'], ENT_QUOTES, 'UTF-8') ?>"<?= (int) $friend['id'] === $selectedId ? ' aria-current="page"' : '' ?>>
                        <span class="conversation-list-avatar" data-friend-activity data-friend-id="<?= (int) $friend['id'] ?>" data-state="<?= htmlspecialchars($friend['activity_state'], ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(activityStatusLabel($friend['activity_state'], $friend['last_active_at'] ?? null), ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"><span><?= htmlspecialchars($friendInitial, ENT_QUOTES, 'UTF-8') ?></span><?php if ($friendAvatar): ?><img src="<?= htmlspecialchars($friendAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy"><?php endif; ?></span>
                        <span class="conversation-list-details">
                            <span class="conversation-list-heading">
                                <strong<?= (int) $friend['id'] === $selectedId ? ' data-selected-friend-name' : '' ?>><?= htmlspecialchars($friendDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                                <?php if ($hasConversation): ?><time datetime="<?= htmlspecialchars(str_replace(' ', 'T', $friend['last_message_at']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(conversationListTimestamp($friend['last_message_at']), ENT_QUOTES, 'UTF-8') ?></time><?php endif; ?>
                            </span>
                            <span class="conversation-list-preview<?= $hasConversation ? '' : ' is-empty' ?>"><?php if ($hasConversation && (int) $friend['last_sender_id'] === $currentUserId): ?><span>You: </span><?php endif; ?><?= htmlspecialchars($hasConversation ? $friend['last_message'] : 'Start a conversation!', ENT_QUOTES, 'UTF-8') ?></span>
                        </span>
                        <?php if ((int) $friend['unread_count'] > 0 && (int) $friend['id'] !== $selectedId): ?><span class="conversation-unread" aria-label="<?= (int) $friend['unread_count'] ?> unread messages"><?= (int) $friend['unread_count'] ?></span><?php endif; ?>
                    </a>
                    <form class="message-friend-pin-form" method="post" action="messages.php">
                        <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="toggle_message_friend_pin">
                        <input type="hidden" name="friend_id" value="<?= (int) $friend['id'] ?>">
                        <?php $messageFriendIsPinned = $friend['messages_pinned_at'] !== null; ?>
                        <button type="submit" aria-label="<?= $messageFriendIsPinned ? 'Unpin' : 'Pin' ?> <?= htmlspecialchars($friendDisplayName, ENT_QUOTES, 'UTF-8') ?> in Messages" aria-pressed="<?= $messageFriendIsPinned ? 'true' : 'false' ?>" title="<?= $messageFriendIsPinned ? 'Unpin from Messages' : ($messagePinnedFriendCount >= 3 ? 'You have reached the 3 friend pin limit' : 'Pin in Messages') ?>"<?= !$messageFriendIsPinned && $messagePinnedFriendCount >= 3 ? ' disabled' : '' ?>><?= $messageFriendIsPinned ? '&#9733;' : '&#9734;' ?></button>
                    </form>
                    </div>
                <?php endforeach; ?>
                <?php if ($friends): ?><p class="conversation-search-empty" data-conversation-search-empty hidden>No friends found.</p><?php endif; ?>
            </aside>
        </section>
        <section class="conversation" aria-label="Conversation">
            <header class="conversation-header">
                <?php if ($selectedFriend): ?>
                    <a class="conversation-mobile-back" href="messages.php" aria-label="Back to friends">&larr;</a>
                    <h2 class="sr-only">Conversation with <?= htmlspecialchars($selectedDisplayName, ENT_QUOTES, 'UTF-8') ?></h2>
                    <a class="conversation-header-person" href="profile.php?id=<?= $selectedId ?>">
                        <span class="conversation-header-avatar" aria-hidden="true"><span><?= htmlspecialchars($selectedInitial, ENT_QUOTES, 'UTF-8') ?></span><?php if ($selectedAvatar): ?><img src="<?= htmlspecialchars($selectedAvatar, ENT_QUOTES, 'UTF-8') ?>" alt=""><?php endif; ?></span>
                        <span class="conversation-header-copy">
                            <strong data-selected-friend-name><?= htmlspecialchars($selectedDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                            <small data-conversation-activity data-state="<?= htmlspecialchars($selectedFriend['activity_state'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($activityLabel, ENT_QUOTES, 'UTF-8') ?></small>
                        </span>
                    </a>
                    <button class="conversation-message-search-toggle" type="button" aria-label="Search messages" title="Search messages" aria-expanded="false" data-message-search-toggle><span class="conversation-message-search-icon" aria-hidden="true"></span></button>
                    <button class="conversation-profile-toggle" type="button" aria-label="Open friend profile" title="Open friend profile" aria-controls="conversation-profile" aria-expanded="false" data-conversation-profile-toggle>:</button>
                <?php else: ?>
                    <h2>Conversation</h2>
                <?php endif; ?>
                <button class="conversation-customize-toggle" type="button" aria-label="Customize Messages background" title="Customize Messages background" aria-controls="messages-customization" aria-expanded="false" data-message-customization-toggle>&#9681;</button>
                <?php if ($appearanceNotice !== ''): ?>
                    <div class="messages-customization-toast" data-message-customization-toast role="status">
                        <span><?= htmlspecialchars($appearanceNotice, ENT_QUOTES, 'UTF-8') ?></span>
                        <button type="button" data-message-customization-toast-close aria-label="Close notification">&times;</button>
                    </div>
                <?php endif; ?>
            </header>
            <?php if ($selectedFriend): ?>
                <div class="conversation-content">
                    <?php if ($hasOlder): ?><a href="messages.php?user=<?= $selectedId ?>&amp;before=<?= (int) $messages[0]['id'] ?>">Older messages</a><?php endif; ?>
                    <?php if ($before): ?><p><a href="messages.php?user=<?= $selectedId ?>">Back to latest messages</a></p><?php endif; ?>
                    <div class="conversation-messages-shell" style="background-color: <?= htmlspecialchars($messagesBackgroundColor, ENT_QUOTES, 'UTF-8') ?>" data-message-background-shell>
                        <div class="conversation-background" style="background-color: <?= htmlspecialchars($messagesBackgroundColor, ENT_QUOTES, 'UTF-8') ?>; background-image: <?= htmlspecialchars($messagesBackgroundImageCss, ENT_QUOTES, 'UTF-8') ?>; background-size: <?= htmlspecialchars($messagesBackgroundSize, ENT_QUOTES, 'UTF-8') ?>; background-repeat: <?= htmlspecialchars($messagesBackgroundRepeat, ENT_QUOTES, 'UTF-8') ?>; filter: blur(<?= $messagesBackgroundBlur ?>px)" data-message-background-surface aria-hidden="true"></div>
                    <div class="conversation-messages" data-message-list data-viewer="<?= $currentUserId ?>" data-viewer-avatar="<?= htmlspecialchars($viewerAvatar, ENT_QUOTES, 'UTF-8') ?>" data-viewer-initial="<?= htmlspecialchars($viewerInitial, ENT_QUOTES, 'UTF-8') ?>" data-viewer-profile="profile.php?id=<?= $currentUserId ?>" data-viewer-name="<?= htmlspecialchars($viewer['username'], ENT_QUOTES, 'UTF-8') ?>" data-poll="<?= $before ? 'false' : 'true' ?>" data-change-cursor="<?= htmlspecialchars($messageChangeCursor, ENT_QUOTES, 'UTF-8') ?>" data-friend-avatar="<?= htmlspecialchars($selectedAvatar, ENT_QUOTES, 'UTF-8') ?>" data-friend-initial="<?= htmlspecialchars($selectedInitial, ENT_QUOTES, 'UTF-8') ?>" data-friend-profile="profile.php?id=<?= $selectedId ?>" data-friend-name="<?= htmlspecialchars($selectedDisplayName, ENT_QUOTES, 'UTF-8') ?>" role="log" aria-label="Messages" tabindex="0">
                        <?php if (!$messages): ?><p data-empty-messages>No messages yet. Say hello!</p><?php endif; ?>
                        <?php foreach ($messages as $messageIndex => $message): ?>
                            <?php
                            $messageIsMine = (int) $message['sender_id'] === $currentUserId;
                            $messageDate = substr($message['created_at'], 0, 10);
                            $previousMessage = $messages[$messageIndex - 1] ?? null;
                            $nextMessage = $messages[$messageIndex + 1] ?? null;
                            $nextStartsNewDay = $nextMessage && substr($nextMessage['created_at'], 0, 10) !== $messageDate;
                            $showsFriendAvatar = !$messageIsMine && (!$nextMessage || $nextStartsNewDay || (int) $nextMessage['sender_id'] !== (int) $message['sender_id']);
                            $showsViewerAvatar = $messageIsMine && (!$nextMessage || $nextStartsNewDay || (int) $nextMessage['sender_id'] !== (int) $message['sender_id']);
                            ?>
                            <?php if (!$previousMessage || substr($previousMessage['created_at'], 0, 10) !== $messageDate): ?><div class="conversation-date-separator" data-message-date-separator="<?= htmlspecialchars($messageDate, ENT_QUOTES, 'UTF-8') ?>"><span><?= htmlspecialchars(conversationDateLabel($message['created_at']), ENT_QUOTES, 'UTF-8') ?></span></div><?php endif; ?>
                            <article class="conversation-message<?= $messageIsMine ? ' is-mine' : ' is-incoming' ?><?= ($showsFriendAvatar || $showsViewerAvatar) ? ' has-avatar' : '' ?>" data-message-id="<?= (int) $message['id'] ?>" data-message-date="<?= htmlspecialchars($messageDate, ENT_QUOTES, 'UTF-8') ?>"<?= $messageIsMine ? ' tabindex="0" aria-label="Your message. Hold for message actions."' : '' ?>>
                                <?php if ($showsFriendAvatar): ?><a class="conversation-message-avatar" href="profile.php?id=<?= $selectedId ?>" aria-label="View <?= htmlspecialchars($selectedFriend['username'], ENT_QUOTES, 'UTF-8') ?>'s profile"><span><?= htmlspecialchars($selectedInitial, ENT_QUOTES, 'UTF-8') ?></span><?php if ($selectedAvatar): ?><img src="<?= htmlspecialchars($selectedAvatar, ENT_QUOTES, 'UTF-8') ?>" alt=""><?php endif; ?></a><?php endif; ?>
                                <?php if ($showsViewerAvatar): ?><a class="conversation-message-avatar is-viewer" href="profile.php?id=<?= $currentUserId ?>" aria-label="View your profile"><span><?= htmlspecialchars($viewerInitial, ENT_QUOTES, 'UTF-8') ?></span><?php if ($viewerAvatar): ?><img src="<?= htmlspecialchars($viewerAvatar, ENT_QUOTES, 'UTF-8') ?>" alt=""><?php endif; ?></a><?php endif; ?>
                                <strong><?= $messageIsMine ? 'You' : htmlspecialchars($selectedDisplayName, ENT_QUOTES, 'UTF-8') ?></strong>
                                <p data-message-content><?= htmlspecialchars($message['content'], ENT_QUOTES, 'UTF-8') ?></p>
                                <small><?php if ($messageIsMine): ?><span class="message-actions"><button type="button" data-message-edit aria-label="Edit message" title="Edit message">&#9998;</button><button type="button" data-message-delete aria-label="Delete message" title="Delete message"><img src="../assets/images/delete-message-icon.png" alt=""></button></span><?php endif; ?><time datetime="<?= htmlspecialchars(str_replace(' ', 'T', $message['created_at']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(conversationMessageTime($message['created_at']), ENT_QUOTES, 'UTF-8') ?></time><span class="message-edited" data-message-edited<?= $message['edited_at'] ? '' : ' hidden' ?>>edited</span><?php if ($messageIsMine): ?><span class="message-read-receipt<?= (int) $message['is_read'] === 1 ? ' is-read' : '' ?>" data-read-receipt aria-label="<?= (int) $message['is_read'] === 1 ? 'Read' : 'Sent' ?>" title="<?= (int) $message['is_read'] === 1 ? 'Read' : 'Sent' ?>" aria-hidden="false"><?= (int) $message['is_read'] === 1 ? '&#10003;&#10003;' : '&#10003;' ?></span><?php endif; ?></small>
                            </article>
                        <?php endforeach; ?>
                        </div>
                    </div>
                    <?php if (!$before): ?>
                    <form method="post" action="messages.php?user=<?= $selectedId ?>" data-message-form data-friend-name="<?= htmlspecialchars($selectedDisplayName, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="typing_client_key" value="">
                        <label class="sr-only" for="message-content">Message</label>
                        <textarea id="message-content" name="content" rows="3" maxlength="2000" required><?= htmlspecialchars($content, ENT_QUOTES, 'UTF-8') ?></textarea>
                        <button type="submit">Send</button>
                    </form>
                    <?php endif; ?>
                    <p class="message-status" data-message-status role="status"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php else: ?>
                <div class="conversation-empty">
                    <?php if (!$error): ?><p>Choose a friend to open your conversation.</p><?php endif; ?>
                    <p class="message-status" data-message-status role="status"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php endif; ?>
        </section>
        <aside class="messages-customization-panel" id="messages-customization" data-message-customization data-open="<?= $appearancePanelOpen ? 'true' : 'false' ?>" data-saved-type="<?= htmlspecialchars($messagesSavedBackgroundType, ENT_QUOTES, 'UTF-8') ?>" data-saved-color="<?= htmlspecialchars($messagesBackgroundColor, ENT_QUOTES, 'UTF-8') ?>" data-saved-image="<?= htmlspecialchars($messagesBackgroundImageUrl, ENT_QUOTES, 'UTF-8') ?>" data-saved-fit="<?= htmlspecialchars($messagesBackgroundFit, ENT_QUOTES, 'UTF-8') ?>" data-saved-blur="<?= $messagesBackgroundBlur ?>" aria-label="Messages customization" hidden>
            <header class="messages-customization-header">
                <h2>Appearance</h2>
                <button type="button" aria-label="Close Messages customization" title="Close" data-message-customization-close>&times;</button>
            </header>
            <form class="messages-customization-form" id="messages-customization-form" method="post" action="messages.php?customize=1<?= $selectedId ? '&amp;user=' . $selectedId : '' ?>" enctype="multipart/form-data">
                <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                <fieldset class="messages-background-modes">
                    <legend>Conversation background</legend>
                    <label><input type="radio" name="background_type" value="color"<?= $messagesBackgroundType === 'color' ? ' checked' : '' ?> data-message-background-mode> Color</label>
                    <label><input type="radio" name="background_type" value="image"<?= $messagesBackgroundType === 'image' ? ' checked' : '' ?> data-message-background-mode> Image</label>
                </fieldset>
                <div class="messages-background-option" data-message-color-option<?= $messagesBackgroundType === 'color' ? '' : ' hidden' ?>>
                    <label for="messages-background-color">Background color</label>
                    <div class="messages-background-color-row">
                        <input id="messages-background-color" type="color" name="background_color" value="<?= htmlspecialchars($messagesBackgroundColor, ENT_QUOTES, 'UTF-8') ?>" data-message-background-color>
                        <output for="messages-background-color" data-message-background-value><?= htmlspecialchars($messagesBackgroundColor, ENT_QUOTES, 'UTF-8') ?></output>
                    </div>
                </div>
                <div class="messages-background-option" data-message-image-option<?= $messagesBackgroundType === 'image' ? '' : ' hidden' ?>>
                    <label for="messages-background-image"><?= $messagesBackgroundImageUrl !== '' ? 'Replace background image' : 'Choose background image' ?></label>
                    <?php if ($messagesBackgroundImageUrl !== ''): ?><img class="messages-background-thumbnail" src="<?= htmlspecialchars($messagesBackgroundImageUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Current Messages background" data-message-background-thumbnail><?php else: ?><div class="messages-background-thumbnail is-empty" data-message-background-thumbnail>No image selected</div><?php endif; ?>
                    <input type="hidden" name="MAX_FILE_SIZE" value="5242880">
                    <input id="messages-background-image" type="file" name="background_image" accept="image/jpeg,image/png,image/webp,image/gif" data-message-background-image>
                    <?php if ($messagesBackgroundImageUrl !== ''): ?>
                        <button type="submit" class="button-secondary messages-image-remove" name="action" value="remove_messages_background_image" formnovalidate>Remove image</button>
                    <?php endif; ?>
                    <fieldset class="messages-image-fit">
                        <legend>Display</legend>
                        <label><input type="radio" name="image_fit" value="cover"<?= $messagesBackgroundFit === 'cover' ? ' checked' : '' ?> data-message-image-fit> Fill</label>
                        <label><input type="radio" name="image_fit" value="contain"<?= $messagesBackgroundFit === 'contain' ? ' checked' : '' ?> data-message-image-fit> Fit</label>
                        <label><input type="radio" name="image_fit" value="tile"<?= $messagesBackgroundFit === 'tile' ? ' checked' : '' ?> data-message-image-fit> Tile</label>
                    </fieldset>
                    <label class="messages-image-blur-control" for="messages-image-blur">
                        <span>Blur <output for="messages-image-blur" data-message-image-blur-value><?= $messagesBackgroundBlur ?>px</output></span>
                        <input id="messages-image-blur" type="range" name="image_blur" min="0" max="20" step="1" value="<?= $messagesBackgroundBlur ?>" data-message-image-blur>
                    </label>
                </div>
                <section class="messages-copy-settings">
                    <label for="messages-copy-source">Copy settings from</label>
                    <div>
                        <select id="messages-copy-source" name="source_region">
                            <?php foreach ($backgroundSourceLabels as $region => $label): ?>
                                <option value="<?= htmlspecialchars($region, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" name="action" value="copy_messages_background" formnovalidate>Copy</button>
                    </div>
                </section>
                <?php if ($appearanceError !== ''): ?><p class="messages-customization-status is-error" role="alert"><?= htmlspecialchars($appearanceError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                <div class="messages-customization-actions">
                    <button type="submit" name="action" value="update_messages_background">Save</button>
                    <button type="button" class="button-secondary" data-message-reset-open>Reset</button>
                </div>
            </form>
        </aside>
        <aside class="conversation-profile" id="conversation-profile" data-conversation-profile aria-label="Conversation profile" hidden>
            <?php if ($selectedFriend): ?>
                <header class="conversation-profile-header">
                    <h2>Profile</h2>
                    <button type="button" aria-label="Close friend profile" title="Close friend profile" data-conversation-profile-close>&times;</button>
                </header>
                <div class="conversation-profile-identity">
                    <span class="conversation-profile-avatar" aria-hidden="true"><span><?= htmlspecialchars($selectedInitial, ENT_QUOTES, 'UTF-8') ?></span><?php if ($selectedAvatar): ?><img src="<?= htmlspecialchars($selectedAvatar, ENT_QUOTES, 'UTF-8') ?>" alt=""><?php endif; ?></span>
                    <div class="conversation-profile-name-row" data-nickname-display>
                        <a href="profile.php?id=<?= $selectedId ?>" data-selected-friend-name><?= htmlspecialchars($selectedDisplayName, ENT_QUOTES, 'UTF-8') ?></a>
                        <button type="button" data-nickname-edit aria-label="Edit nickname" title="Edit nickname">&#9998;</button>
                    </div>
                    <form class="conversation-nickname-form" method="post" action="messages.php?user=<?= $selectedId ?>" data-nickname-form data-nickname="<?= htmlspecialchars($selectedFriend['nickname'] ?? '', ENT_QUOTES, 'UTF-8') ?>" hidden>
                        <input type="hidden" name="action" value="update_nickname">
                        <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                        <label class="sr-only" for="friend-nickname">Nickname</label>
                        <input id="friend-nickname" name="nickname" type="text" maxlength="50" value="<?= htmlspecialchars($selectedDisplayName, ENT_QUOTES, 'UTF-8') ?>" placeholder="Friend's nickname" autocomplete="off">
                        <button type="submit" aria-label="Save nickname" title="Save nickname">&#10003;</button>
                        <button type="button" data-nickname-cancel aria-label="Cancel nickname editing" title="Cancel">&times;</button>
                    </form>
                    <p class="conversation-nickname-status" data-nickname-status role="status" aria-live="polite"></p>
                    <span class="conversation-profile-username" data-selected-friend-username<?= $selectedDisplayName === $selectedFriend['username'] ? ' hidden' : '' ?>>@<?= htmlspecialchars($selectedFriend['username'], ENT_QUOTES, 'UTF-8') ?></span>
                    <small data-conversation-activity data-state="<?= htmlspecialchars($selectedFriend['activity_state'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($activityLabel, ENT_QUOTES, 'UTF-8') ?></small>
                </div>
                <?php if (($selectedFriend['custom_status_audience'] ?? 'friends') !== 'none' && trim($selectedFriend['status_text'] ?? '') !== ''): ?><p class="conversation-profile-status"><?= htmlspecialchars($selectedFriend['status_text'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                <div class="conversation-profile-sections">
                    <div class="conversation-profile-section-row" aria-disabled="true">
                        <span>Media</span>
                        <strong>0</strong>
                    </div>
                    <details class="conversation-profile-section">
                        <summary><span>Shared links</span><strong><?= count($sharedLinks) ?></strong><span class="conversation-profile-chevron" aria-hidden="true">&gt;</span></summary>
                        <div class="conversation-profile-section-content">
                            <?php if (!$sharedLinks): ?>
                                <p>No links shared yet.</p>
                            <?php else: ?>
                                <ul class="conversation-shared-links">
                                    <?php foreach ($sharedLinks as $url): ?><li><a href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?></a></li><?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </details>
                    <details class="conversation-profile-section">
                        <summary><span>Mutual friends</span><strong><?= count($mutualFriends) ?></strong><span class="conversation-profile-chevron" aria-hidden="true">&gt;</span></summary>
                        <div class="conversation-profile-section-content">
                            <?php if (!$mutualFriends): ?>
                                <p>No mutual friends.</p>
                            <?php else: ?>
                                <ul class="conversation-mutual-friends">
                                    <?php foreach ($mutualFriends as $mutualFriend): ?>
                                        <?php
                                        $mutualAvatar = safeLocalAvatarPath(is_string($mutualFriend['avatar_path'] ?? null) ? $mutualFriend['avatar_path'] : null, '../');
                                        $mutualInitial = mb_strtoupper(mb_substr($mutualFriend['username'], 0, 1));
                                        ?>
                                        <li><a href="profile.php?id=<?= (int) $mutualFriend['id'] ?>"><span class="conversation-mutual-avatar" aria-hidden="true"><span><?= htmlspecialchars($mutualInitial, ENT_QUOTES, 'UTF-8') ?></span><?php if ($mutualAvatar): ?><img src="<?= htmlspecialchars($mutualAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy"><?php endif; ?></span><span><?= htmlspecialchars($mutualFriend['username'], ENT_QUOTES, 'UTF-8') ?></span></a></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </details>
                </div>
                <div class="conversation-profile-actions">
                    <button type="button" class="conversation-profile-share" data-share-profile data-profile-url="profile.php?id=<?= $selectedId ?>">Share profile</button>
                    <p data-share-profile-status role="status" aria-live="polite"></p>
                </div>
            <?php endif; ?>
        </aside>
        <small class="messages-page-copyright">&copy;2026 NexusSpace</small>
    </main>
    <dialog class="messages-image-crop-dialog" data-message-image-crop-dialog>
        <div class="messages-image-crop-heading">
            <h2>Frame background image</h2>
            <button type="button" data-message-image-crop-cancel aria-label="Close background image editor">&times;</button>
        </div>
        <div class="messages-image-crop-stage">
            <canvas width="1280" height="720" data-message-image-crop-canvas aria-label="Messages background crop preview"></canvas>
            <p data-message-image-crop-status role="status">Loading preview...</p>
        </div>
        <label class="messages-image-zoom-control" for="messages-image-crop-zoom">
            <span>Zoom</span>
            <input id="messages-image-crop-zoom" type="range" min="1" max="3" step="0.01" value="1" data-message-image-crop-zoom>
        </label>
        <div class="messages-image-crop-actions">
            <button type="button" class="button-secondary" data-message-image-crop-cancel>Cancel</button>
            <button type="button" data-message-image-crop-save aria-label="Use framed background image">&#10003;</button>
        </div>
    </dialog>
    <dialog class="messages-reset-dialog" data-message-reset-dialog>
        <div class="messages-reset-heading">
            <h2>Reset appearance?</h2>
            <button type="button" data-message-reset-cancel aria-label="Close reset confirmation">&times;</button>
        </div>
        <p>Are you sure you want to reset your settings completely? Your settings will go into the void and never return.</p>
        <div class="messages-reset-actions">
            <button type="button" class="button-secondary" data-message-reset-cancel>Cancel</button>
            <button type="submit" form="messages-customization-form" name="action" value="reset_messages_background" formnovalidate>Reset everything</button>
        </div>
    </dialog>
</body>
</html>
