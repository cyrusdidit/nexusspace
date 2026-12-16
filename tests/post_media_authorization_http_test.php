<?php

// Run against a local NexusSpace server with cURL and mysqli enabled.
// Creates disposable users and a post media file, then removes them in finally.
declare(strict_types=1);

$base = rtrim(getenv('NEXUSSPACE_TEST_URL') ?: 'http://nexusspace.test', '/');
$suffix = bin2hex(random_bytes(5));
$names = ['codex_tmp_owner_' . $suffix, 'codex_tmp_friend_' . $suffix];
$emails = ['codex-owner-' . $suffix . '@example.invalid', 'codex-friend-' . $suffix . '@example.invalid'];
$password = 'NexusTest!' . random_int(10000000, 99999999);
$cookies = [tempnam(sys_get_temp_dir(), 'nexus-owner-'), tempnam(sys_get_temp_dir(), 'nexus-friend-'), tempnam(sys_get_temp_dir(), 'nexus-stranger-')];
$ids = [0, 0];
$postId = 0;
$filename = '';
$mediaFile = '';
$createdMediaDirectory = false;
$checks = 0;
$failure = null;
$conn = null;

function requestPostMediaTest(string $cookie, string $path, array $headers = [], ?array $data = null): array
{
    global $base;
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie, CURLOPT_TIMEOUT => 15, CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => $headers]);
    if ($data !== null) curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data]);
    $response = curl_exec($curl);
    if ($response === false) {
        $error = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('HTTP request failed: ' . $error);
    }
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $responseHeaders = substr($response, 0, $headerSize);
    $body = substr($response, $headerSize);
    curl_close($curl);
    return [$status, $responseHeaders, $body];
}

function checkPostMediaTest(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
    echo "PASS {$message}\n";
}

function createPostMediaTestAccount(mysqli $conn, string $username, string $email, string $password): int
{
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $statement = mysqli_prepare($conn, 'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)');
    mysqli_stmt_bind_param($statement, 'sss', $username, $email, $passwordHash);
    mysqli_stmt_execute($statement);
    $userId = (int) mysqli_insert_id($conn);
    mysqli_stmt_close($statement);
    return $userId;
}

function loginPostMediaTestAccount(string $cookie, string $username, string $password): void
{
    [$status, , $loginPage] = requestPostMediaTest($cookie, '/pages/login.php');
    if ($status !== 200 || preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $loginPage, $token) !== 1) {
        throw new RuntimeException('Login form or CSRF token unavailable.');
    }
    [$status] = requestPostMediaTest($cookie, '/pages/login.php', [], [
        'csrf_token' => $token[1], 'identity' => $username, 'password' => $password,
    ]);
    if ($status !== 302) throw new RuntimeException('Disposable test account could not log in.');
}

try {
    require __DIR__ . '/../includes/db_connect.php';
    require_once __DIR__ . '/../includes/notifications.php';
    $ids[0] = createPostMediaTestAccount($conn, $names[0], $emails[0], $password);
    $ids[1] = createPostMediaTestAccount($conn, $names[1], $emails[1], $password);
    loginPostMediaTestAccount($cookies[0], $names[0], $password);
    loginPostMediaTestAccount($cookies[1], $names[1], $password);
    checkPostMediaTest($ids[0] > 0 && $ids[1] > 0, 'Disposable owner and friend accounts are created.');

    $statement = mysqli_prepare($conn, 'INSERT INTO friends (user_id, friend_id) VALUES (?, ?), (?, ?)');
    mysqli_stmt_bind_param($statement, 'iiii', $ids[0], $ids[1], $ids[1], $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    $statement = mysqli_prepare($conn, "INSERT INTO posts (user_id, title, content, visibility) VALUES (?, 'media access test', 'temporary media access test', 'friends')");
    mysqli_stmt_bind_param($statement, 'i', $ids[0]);
    mysqli_stmt_execute($statement);
    $postId = (int) mysqli_insert_id($conn);
    mysqli_stmt_close($statement);

    [$status] = requestPostMediaTest($cookies[2], '/post-actions.php', [], [
        'action' => 'edit_post', 'post_id' => (string) $postId, 'csrf_token' => 'missing',
        'title' => 'unauthorized edit', 'content' => 'must not be saved', 'visibility' => 'public',
    ]);
    checkPostMediaTest($status === 401, 'Unauthenticated post mutations are rejected.');

    [$status, , $friendProfile] = requestPostMediaTest($cookies[1], '/pages/profile.php');
    checkPostMediaTest($status === 200 && preg_match('/data-post-csrf="([a-f0-9]{64})"/', $friendProfile, $friendToken) === 1,
        'Friend receives a post-action CSRF token for their own session.');
    [$status, , $ownerProfile] = requestPostMediaTest($cookies[0], '/pages/profile.php?id=' . $ids[0]);
    checkPostMediaTest($status === 200 && preg_match('/data-post-csrf="([a-f0-9]{64})"/', $ownerProfile, $ownerToken) === 1,
        'Post owner can load their profile and post token.');
    [$status] = requestPostMediaTest($cookies[1], '/post-actions.php', [], [
        'action' => 'edit_post', 'post_id' => (string) $postId, 'csrf_token' => 'forged',
        'title' => 'csrf edit', 'content' => 'must not be saved', 'visibility' => 'public',
    ]);
    checkPostMediaTest($status === 403, 'A forged post-action CSRF token is rejected.');
    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-actions.php', [], [
        'action' => 'edit_post', 'post_id' => (string) $postId, 'csrf_token' => $friendToken[1],
        'context' => 'profile', 'title' => 'unauthorized edit', 'content' => 'must not be saved', 'visibility' => 'public',
    ]);
    $result = json_decode($body, true);
    checkPostMediaTest($status === 403 && !($result['ok'] ?? true), 'A friend cannot edit the post owner’s post.');
    $statement = mysqli_prepare($conn, 'SELECT title, content, visibility FROM posts WHERE id = ? AND user_id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'ii', $postId, $ids[0]);
    mysqli_stmt_execute($statement);
    $unchangedPost = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: [];
    mysqli_stmt_close($statement);
    checkPostMediaTest(($unchangedPost['title'] ?? null) === 'media access test'
        && ($unchangedPost['content'] ?? null) === 'temporary media access test'
        && ($unchangedPost['visibility'] ?? null) === 'friends', 'Rejected non-owner edit leaves post data unchanged.');

    $commentText = 'temporary visible comment';
    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-actions.php', [], [
        'action' => 'add_comment', 'post_id' => (string) $postId, 'csrf_token' => $friendToken[1], 'content' => $commentText,
    ]);
    $commentResult = json_decode($body, true);
    checkPostMediaTest($status === 200 && ($commentResult['ok'] ?? false), 'Mutual friend can comment on a friends-only post.');
    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-updates.php', [], [
        'csrf_token' => $friendToken[1], 'context' => 'profile', 'profile_user_id' => (string) $ids[0],
        'mode' => 'refresh', 'post_ids' => json_encode([$postId]),
    ]);
    $friendFeed = json_decode($body, true);
    checkPostMediaTest($status === 200 && in_array($postId, $friendFeed['availableIds'] ?? [], true), 'Mutual friend feed includes the friends-only post.');
    [$status, , $body] = requestPostMediaTest($cookies[0], '/post-updates.php', [], [
        'csrf_token' => $ownerToken[1], 'context' => 'profile', 'profile_user_id' => (string) $ids[0],
        'mode' => 'refresh', 'post_ids' => json_encode([$postId]),
    ]);
    $ownerFeed = json_decode($body, true);
    checkPostMediaTest($status === 200 && str_contains($ownerFeed['posts'][0]['cardHtml'] ?? '', $commentText), 'Post owner can see the comment in the profile feed.');
    [$status, , $body] = requestPostMediaTest($cookies[0], '/notifications.php');
    $ownerNotifications = json_decode($body, true);
    checkPostMediaTest($status === 200 && count(array_filter($ownerNotifications['notifications'] ?? [],
        static fn(array $notification): bool => ($notification['type'] ?? '') === 'post_comment' && (int) ($notification['actor_id'] ?? 0) === $ids[1])) > 0,
        'Post owner receives a notification for the visible friend comment.');
    $commentNotification = array_values(array_filter($ownerNotifications['notifications'] ?? [],
        static fn(array $notification): bool => ($notification['type'] ?? '') === 'post_comment' && (int) ($notification['actor_id'] ?? 0) === $ids[1]))[0] ?? null;
    checkPostMediaTest(is_array($commentNotification) && ($commentNotification['url'] ?? '') === 'index.php#post-' . $postId
        && empty($commentNotification['is_read']), 'Comment notification starts unread and links to its post.');
    $commentId = (int) ($commentNotification['entity_id'] ?? 0);
    $notificationId = (int) ($commentNotification['id'] ?? 0);
    $statement = mysqli_prepare($conn, 'SELECT content FROM post_comments WHERE id = ? AND post_id = ? AND user_id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'iii', $commentId, $postId, $ids[1]);
    mysqli_stmt_execute($statement);
    $commentRow = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: [];
    mysqli_stmt_close($statement);
    checkPostMediaTest($commentId > 0 && ($commentRow['content'] ?? '') === $commentText,
        'Comment notification points to the exact comment that created it.');

    createNotification($conn, $ids[0], $ids[1], 'post_comment', $commentId, $postId, 'post_comment:' . $commentId);
    $statement = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM notifications WHERE recipient_id = ? AND dedupe_key = ?');
    $commentDedupeKey = 'post_comment:' . $commentId;
    mysqli_stmt_bind_param($statement, 'is', $ids[0], $commentDedupeKey);
    mysqli_stmt_execute($statement);
    $deduplicatedCount = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total'];
    mysqli_stmt_close($statement);
    checkPostMediaTest($deduplicatedCount === 1, 'Repeating a notification event does not create a duplicate.');

    [$status, , $ownerDashboard] = requestPostMediaTest($cookies[0], '/');
    if ($status !== 200 || preg_match('/data-notifications-csrf="([a-f0-9]{64})"/', $ownerDashboard, $notificationToken) !== 1) {
        throw new RuntimeException('Dashboard notification controls or CSRF token unavailable.');
    }
    [$status, , $body] = requestPostMediaTest($cookies[0], '/notifications.php', [], [
        'csrf_token' => $notificationToken[1], 'action' => 'read', 'notification_id' => (string) $notificationId,
    ]);
    $readResult = json_decode($body, true);
    checkPostMediaTest($status === 200 && ($readResult['ok'] ?? false), 'Recipient can mark one notification as read.');
    [$status, , $body] = requestPostMediaTest($cookies[0], '/notifications.php');
    $ownerNotifications = json_decode($body, true);
    $readNotification = array_values(array_filter($ownerNotifications['notifications'] ?? [],
        static fn(array $notification): bool => (int) ($notification['id'] ?? 0) === $notificationId))[0] ?? null;
    checkPostMediaTest($status === 200 && is_array($readNotification) && !empty($readNotification['is_read'])
        && ($ownerNotifications['unreadTotal'] ?? -1) === 0, 'Read state and unread total stay in sync.');

    createNotification($conn, $ids[0], $ids[1], 'friend_accept', $ids[1], null, 'test-read-all:' . $suffix);
    [$status, , $body] = requestPostMediaTest($cookies[0], '/notifications.php', [], [
        'csrf_token' => $notificationToken[1], 'action' => 'read_all',
    ]);
    $readAllResult = json_decode($body, true);
    $statement = mysqli_prepare($conn, 'SELECT is_read, read_at FROM notifications WHERE recipient_id = ? AND dedupe_key = ? LIMIT 1');
    $readAllKey = 'test-read-all:' . $suffix;
    mysqli_stmt_bind_param($statement, 'is', $ids[0], $readAllKey);
    mysqli_stmt_execute($statement);
    $readAllRow = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: [];
    mysqli_stmt_close($statement);
    checkPostMediaTest($status === 200 && ($readAllResult['ok'] ?? false) && !empty($readAllRow['is_read'])
        && !empty($readAllRow['read_at']), 'Mark all read records both read state and timestamp.');

    $statement = mysqli_prepare($conn, 'UPDATE post_comments SET deleted_at = NOW() WHERE id = ? AND post_id = ?');
    mysqli_stmt_bind_param($statement, 'ii', $commentId, $postId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, , $body] = requestPostMediaTest($cookies[0], '/notifications.php');
    $ownerNotifications = json_decode($body, true);
    checkPostMediaTest($status === 200 && !in_array($notificationId, array_column($ownerNotifications['notifications'] ?? [], 'id'), true),
        'Notifications for deleted comments are omitted.');
    $statement = mysqli_prepare($conn, 'UPDATE post_comments SET deleted_at = NULL WHERE id = ? AND post_id = ?');
    mysqli_stmt_bind_param($statement, 'ii', $commentId, $postId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    $statement = mysqli_prepare($conn, 'UPDATE posts SET admin_removed_at = NOW() WHERE id = ? AND user_id = ?');
    mysqli_stmt_bind_param($statement, 'ii', $postId, $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, , $body] = requestPostMediaTest($cookies[0], '/notifications.php');
    $ownerNotifications = json_decode($body, true);
    checkPostMediaTest($status === 200 && !in_array($notificationId, array_column($ownerNotifications['notifications'] ?? [], 'id'), true),
        'Notifications targeting an admin-removed post are omitted.');
    $statement = mysqli_prepare($conn, 'UPDATE posts SET admin_removed_at = NULL WHERE id = ? AND user_id = ?');
    mysqli_stmt_bind_param($statement, 'ii', $postId, $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    $mediaDirectory = __DIR__ . '/../uploads/posts';
    if (!is_dir($mediaDirectory)) {
        if (!mkdir($mediaDirectory, 0755, true)) throw new RuntimeException('Could not create the temporary post media directory.');
        $createdMediaDirectory = true;
    }
    $filename = 'post-' . $ids[0] . '-' . bin2hex(random_bytes(12)) . '.jpg';
    $relative = 'uploads/posts/' . $filename;
    $mediaFile = realpath(__DIR__ . '/../uploads/posts') . DIRECTORY_SEPARATOR . $filename;
    if (!str_starts_with(strtolower($mediaFile), strtolower(realpath(__DIR__ . '/../uploads/posts') . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('Temporary media path escaped uploads/posts.');
    }
    $payload = 'temporary-media-payload';
    if (file_put_contents($mediaFile, $payload) !== strlen($payload)) throw new RuntimeException('Could not create temporary media file.');
    $statement = mysqli_prepare($conn, 'INSERT INTO post_media (post_id, media_path, media_type, sort_order) VALUES (?, ?, \'image\', 0)');
    mysqli_stmt_bind_param($statement, 'is', $postId, $relative);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    // The PHP built-in test server does not process Apache .htaccess rewrites;
    // exercise their protected handler directly via post-media.php.
    $url = '/post-media.php?file=' . rawurlencode($filename);
    [$status, , $body] = requestPostMediaTest($cookies[0], $url);
    checkPostMediaTest($status === 200 && $body === $payload, 'Post owner can load friends-only media through the existing URL.');
    [$status, , $body] = requestPostMediaTest($cookies[1], $url);
    checkPostMediaTest($status === 200 && $body === $payload, 'Friend can load friends-only media.');
    [$status] = requestPostMediaTest($cookies[2], $url);
    checkPostMediaTest($status === 404, 'Unauthenticated stranger cannot load friends-only media.');
    [$status, $headers, $body] = requestPostMediaTest($cookies[1], $url, ['Range: bytes=0-3']);
    checkPostMediaTest($status === 206 && $body === 'temp' && stripos($headers, 'Content-Range: bytes 0-3/' . strlen($payload)) !== false,
        'Video style byte range requests receive a bounded partial response.');

    $statement = mysqli_prepare($conn, 'DELETE FROM friends WHERE user_id = ? AND friend_id = ?');
    mysqli_stmt_bind_param($statement, 'ii', $ids[1], $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status] = requestPostMediaTest($cookies[1], $url);
    checkPostMediaTest($status === 404, 'A one-sided friendship row cannot grant friends-only media access.');

    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-updates.php', [], [
        'csrf_token' => $friendToken[1], 'context' => 'profile', 'profile_user_id' => (string) $ids[0],
        'mode' => 'refresh', 'post_ids' => json_encode([$postId]),
    ]);
    $friendFeed = json_decode($body, true);
    checkPostMediaTest($status === 200 && !in_array($postId, $friendFeed['availableIds'] ?? [], true), 'One-sided friendship cannot reveal a friends-only post in profile feed updates.');

    $statement = mysqli_prepare($conn, "UPDATE posts SET visibility = 'public' WHERE id = ? AND user_id = ?");
    mysqli_stmt_bind_param($statement, 'ii', $postId, $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-updates.php', [], [
        'csrf_token' => $friendToken[1], 'context' => 'profile', 'profile_user_id' => (string) $ids[0],
        'mode' => 'refresh', 'post_ids' => json_encode([$postId]),
    ]);
    $friendFeed = json_decode($body, true);
    checkPostMediaTest($status === 200 && in_array($postId, $friendFeed['availableIds'] ?? [], true), 'Public post appears in profile feed updates without a mutual friendship.');
    [$status, , $body] = requestPostMediaTest($cookies[1], $url);
    checkPostMediaTest($status === 200 && $body === $payload, 'Public post media is available without a mutual friendship.');

    $statement = mysqli_prepare($conn, "UPDATE posts SET visibility = 'friends' WHERE id = ? AND user_id = ?");
    mysqli_stmt_bind_param($statement, 'ii', $postId, $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-updates.php', [], [
        'csrf_token' => $friendToken[1], 'context' => 'profile', 'profile_user_id' => (string) $ids[0],
        'mode' => 'refresh', 'post_ids' => json_encode([$postId]),
    ]);
    $friendFeed = json_decode($body, true);
    checkPostMediaTest($status === 200 && !in_array($postId, $friendFeed['availableIds'] ?? [], true), 'Changing a public post back to friends-only removes it from a nonfriend feed.');

    $statement = mysqli_prepare($conn, 'INSERT INTO friends (user_id, friend_id) VALUES (?, ?)');
    mysqli_stmt_bind_param($statement, 'ii', $ids[1], $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    $statement = mysqli_prepare($conn, 'INSERT INTO user_blocks (blocker_id, blocked_id) VALUES (?, ?)');
    mysqli_stmt_bind_param($statement, 'ii', $ids[1], $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status] = requestPostMediaTest($cookies[1], $url);
    checkPostMediaTest($status === 404, 'A viewer blocking the owner prevents friends-only media access.');
    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-updates.php', [], [
        'csrf_token' => $friendToken[1], 'context' => 'profile', 'profile_user_id' => (string) $ids[0],
        'mode' => 'refresh', 'post_ids' => json_encode([$postId]),
    ]);
    $friendFeed = json_decode($body, true);
    checkPostMediaTest($status === 200 && !in_array($postId, $friendFeed['availableIds'] ?? [], true), 'A viewer blocking the owner hides the owner’s posts from live feed updates.');
    $statement = mysqli_prepare($conn, 'DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?');
    mysqli_stmt_bind_param($statement, 'ii', $ids[1], $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    $statement = mysqli_prepare($conn, 'INSERT INTO user_blocks (blocker_id, blocked_id) VALUES (?, ?)');
    mysqli_stmt_bind_param($statement, 'ii', $ids[0], $ids[1]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status] = requestPostMediaTest($cookies[1], $url);
    checkPostMediaTest($status === 404, 'The owner blocking a viewer prevents friends-only media access too.');
    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-updates.php', [], [
        'csrf_token' => $friendToken[1], 'context' => 'profile', 'profile_user_id' => (string) $ids[0],
        'mode' => 'refresh', 'post_ids' => json_encode([$postId]),
    ]);
    $friendFeed = json_decode($body, true);
    checkPostMediaTest($status === 200 && !in_array($postId, $friendFeed['availableIds'] ?? [], true), 'The owner blocking a viewer hides posts from live feed updates too.');
    [$status, , $body] = requestPostMediaTest($cookies[1], '/post-actions.php', [], [
        'action' => 'add_comment', 'post_id' => (string) $postId, 'csrf_token' => $friendToken[1], 'content' => 'blocked comment attempt',
    ]);
    checkPostMediaTest($status === 404, 'A blocked friend cannot add a comment to the owner’s post.');

    [$status, , $body] = requestPostMediaTest($cookies[0], '/post-updates.php', [], [
        'csrf_token' => $ownerToken[1], 'context' => 'profile', 'profile_user_id' => (string) $ids[0],
        'mode' => 'refresh', 'post_ids' => json_encode([$postId]),
    ]);
    $ownerFeed = json_decode($body, true);
    checkPostMediaTest($status === 200 && in_array($postId, $ownerFeed['availableIds'] ?? [], true)
        && !str_contains($ownerFeed['posts'][0]['cardHtml'] ?? '', $commentText), 'Blocking a commenter hides their comments while preserving the owner’s own post.');
    [$status, , $body] = requestPostMediaTest($cookies[0], '/notifications.php');
    $ownerNotifications = json_decode($body, true);
    checkPostMediaTest($status === 200 && count(array_filter($ownerNotifications['notifications'] ?? [],
        static fn(array $notification): bool => ($notification['type'] ?? '') === 'post_comment' && (int) ($notification['actor_id'] ?? 0) === $ids[1])) === 0,
        'Blocking the commenter also removes their notification.');

    $statement = mysqli_prepare($conn, "UPDATE posts SET visibility = 'public' WHERE id = ? AND user_id = ?");
    mysqli_stmt_bind_param($statement, 'ii', $postId, $ids[0]);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, , $body] = requestPostMediaTest($cookies[2], $url);
    checkPostMediaTest($status === 200 && $body === $payload, 'An unauthenticated visitor can load public post media.');
} catch (Throwable $exception) {
    $failure = $exception->getMessage();
} finally {
    try {
        if ($conn instanceof mysqli) {
            if ($postId > 0) {
                $statement = mysqli_prepare($conn, 'DELETE FROM posts WHERE id = ?');
                mysqli_stmt_bind_param($statement, 'i', $postId);
                mysqli_stmt_execute($statement);
                mysqli_stmt_close($statement);
            }
            foreach ($ids as $index => $id) {
                if ($id > 0) {
                    $statement = mysqli_prepare($conn, 'DELETE FROM users WHERE id = ? AND username = ? AND email = ?');
                    mysqli_stmt_bind_param($statement, 'iss', $id, $names[$index], $emails[$index]);
                    mysqli_stmt_execute($statement);
                    mysqli_stmt_close($statement);
                }
            }
            mysqli_close($conn);
        }
    } catch (Throwable $cleanupError) {
        $failure = ($failure ? $failure . '; ' : '') . 'Database cleanup failed: ' . $cleanupError->getMessage();
    }
    $uploadsDirectory = realpath(__DIR__ . '/../uploads/posts');
    if ($mediaFile !== '' && $uploadsDirectory !== false && is_file($mediaFile)
        && str_starts_with(strtolower(realpath($mediaFile) ?: ''), strtolower($uploadsDirectory . DIRECTORY_SEPARATOR))) {
        unlink($mediaFile);
    }
    foreach ($cookies as $cookie) if (is_file($cookie)) unlink($cookie);
    if ($createdMediaDirectory && is_dir($mediaDirectory) && count(scandir($mediaDirectory) ?: []) === 2) rmdir($mediaDirectory);
}

if ($failure !== null) {
    fwrite(STDERR, "FAIL {$failure}\n");
    exit(1);
}

echo "Post media authorization HTTP test passed ({$checks} checks).\n";
