<?php

// Run against a local NexusSpace server with the PHP cURL and mysqli extensions enabled.
// Creates disposable accounts and removes them in a finally block.
declare(strict_types=1);

$base = rtrim(getenv('NEXUSSPACE_TEST_URL') ?: 'http://nexusspace.test', '/');
$suffix = bin2hex(random_bytes(5));
$viewerName = 'codex_tmp_v_' . $suffix;
$targetName = 'codex_tmp_t_' . $suffix;
$strangerName = 'codex_tmp_s_' . $suffix;
$viewerEmail = 'codex-viewer-' . $suffix . '@example.invalid';
$targetEmail = 'codex-target-' . $suffix . '@example.invalid';
$strangerEmail = 'codex-stranger-' . $suffix . '@example.invalid';
$viewerPassword = 'NexusTest!' . random_int(10000000, 99999999);
$targetPassword = 'NexusTest!' . random_int(10000000, 99999999);
$strangerPassword = 'NexusTest!' . random_int(10000000, 99999999);
$viewerCookie = tempnam(sys_get_temp_dir(), 'nexus-viewer-');
$targetCookie = tempnam(sys_get_temp_dir(), 'nexus-target-');
$strangerCookie = tempnam(sys_get_temp_dir(), 'nexus-stranger-');
$viewerId = 0;
$targetId = 0;
$strangerId = 0;
$checks = 0;
$failure = null;
$conn = null;

function requestMessageVisibilityTest(string $cookieJar, string $path, ?array $data = null): array
{
    global $base;

    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_PROXY => '',
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($data !== null) {
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($data)]);
    }

    $response = curl_exec($curl);
    if ($response === false) {
        $error = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('HTTP request failed: ' . $error);
    }

    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    curl_close($curl);

    return [$status, substr($response, $headerSize)];
}

function checkMessageVisibilityTest(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
    echo "PASS {$message}\n";
}

function createMessageVisibilityTestAccount(mysqli $conn, string $cookieJar, string $username, string $email, string $password): int
{
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $statement = mysqli_prepare($conn, 'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)');
    mysqli_stmt_bind_param($statement, 'sss', $username, $email, $passwordHash);
    mysqli_stmt_execute($statement);
    $userId = (int) mysqli_insert_id($conn);
    mysqli_stmt_close($statement);

    [$status, $html] = requestMessageVisibilityTest($cookieJar, '/pages/login.php');
    if ($status !== 200 || !preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $html, $token)) {
        throw new RuntimeException('Login form or CSRF token unavailable.');
    }
    [$status] = requestMessageVisibilityTest($cookieJar, '/pages/login.php', [
        'csrf_token' => $token[1], 'identity' => $username, 'password' => $password,
    ]);
    if ($status !== 302) throw new RuntimeException('Disposable account could not log in.');
    return $userId;
}

try {
    require __DIR__ . '/../includes/db_connect.php';
    $viewerId = createMessageVisibilityTestAccount($conn, $viewerCookie, $viewerName, $viewerEmail, $viewerPassword);
    $targetId = createMessageVisibilityTestAccount($conn, $targetCookie, $targetName, $targetEmail, $targetPassword);
    $strangerId = createMessageVisibilityTestAccount($conn, $strangerCookie, $strangerName, $strangerEmail, $strangerPassword);
    checkMessageVisibilityTest($viewerId > 0 && $targetId > 0 && $strangerId > 0, 'Three disposable accounts are created and authenticated.');

    $statement = mysqli_prepare($conn, 'INSERT INTO friends (user_id, friend_id) VALUES (?, ?), (?, ?)');
    mysqli_stmt_bind_param($statement, 'iiii', $viewerId, $targetId, $targetId, $viewerId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    [$status, $viewerProfileHtml] = requestMessageVisibilityTest($viewerCookie, '/pages/profile.php');
    if ($status !== 200 || !preg_match('/name="token" value="([a-f0-9]{64})"/', $viewerProfileHtml, $profileToken)) {
        throw new RuntimeException('Profile edit form or CSRF token unavailable.');
    }
    $forgedBio = 'unauthorized-' . $suffix;
    [$status] = requestMessageVisibilityTest($viewerCookie, '/pages/profile.php?id=' . $targetId, [
        'action' => 'update_bio', 'token' => $profileToken[1], 'bio' => $forgedBio,
    ]);
    $statement = mysqli_prepare($conn, 'SELECT bio FROM users WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    $targetBio = mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['bio'] ?? null;
    mysqli_stmt_close($statement);
    checkMessageVisibilityTest($status === 403 && $targetBio !== $forgedBio, 'A user cannot edit another account’s profile bio, even with their own valid form token.');

    $notificationKey = 'message_auth_test:' . $suffix;
    $statement = mysqli_prepare($conn, "INSERT INTO notifications (recipient_id, actor_id, type, entity_id, dedupe_key) VALUES (?, ?, 'message', 1, ?)");
    mysqli_stmt_bind_param($statement, 'iis', $viewerId, $targetId, $notificationKey);
    mysqli_stmt_execute($statement);
    $messageNotificationId = (int) mysqli_insert_id($conn);
    mysqli_stmt_close($statement);
    $statement = mysqli_prepare($conn, 'INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)');
    $messageContent = 'temporary visibility test message';
    mysqli_stmt_bind_param($statement, 'iis', $targetId, $viewerId, $messageContent);
    mysqli_stmt_execute($statement);
    $testMessageId = (int) mysqli_insert_id($conn);
    mysqli_stmt_close($statement);

    [$status, $viewerMessagesHtml] = requestMessageVisibilityTest($viewerCookie, '/pages/messages.php?user=' . $targetId);
    if ($status !== 200 || !preg_match('/name="token" value="([a-f0-9]{64})"/', $viewerMessagesHtml, $messageToken)) {
        throw new RuntimeException('Messages form or CSRF token unavailable.');
    }
    [$status] = requestMessageVisibilityTest($viewerCookie, '/pages/messages.php?user=' . $targetId, [
        'action' => 'edit_message', 'message_id' => (string) $testMessageId,
        'token' => $messageToken[1], 'content' => 'forged recipient edit',
    ]);
    $statement = mysqli_prepare($conn, 'SELECT content FROM messages WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'i', $testMessageId);
    mysqli_stmt_execute($statement);
    $storedMessage = mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['content'] ?? null;
    mysqli_stmt_close($statement);
    checkMessageVisibilityTest($status === 404 && $storedMessage === $messageContent, 'A message recipient cannot edit the sender’s message.');

    [$status, $targetMessagesHtml] = requestMessageVisibilityTest($targetCookie, '/pages/messages.php?user=' . $viewerId);
    if ($status !== 200 || !preg_match('/name="token" value="([a-f0-9]{64})"/', $targetMessagesHtml, $senderMessageToken)) {
        throw new RuntimeException('Sender Messages form or CSRF token unavailable.');
    }
    [$status] = requestMessageVisibilityTest($targetCookie, '/pages/messages.php?user=' . $viewerId, [
        'action' => 'edit_message', 'message_id' => (string) $testMessageId,
        'token' => $senderMessageToken[1], 'content' => 'authorized sender edit',
    ]);
    $statement = mysqli_prepare($conn, 'SELECT content FROM messages WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'i', $testMessageId);
    mysqli_stmt_execute($statement);
    $storedMessage = mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['content'] ?? null;
    mysqli_stmt_close($statement);
    checkMessageVisibilityTest($status === 302 && $storedMessage === 'authorized sender edit', 'A sender can edit their own message to the intended friend.');
    $messageContent = 'authorized sender edit';

    $statement = mysqli_prepare($conn, "INSERT INTO spotify_connections (user_id, spotify_user_id, access_token, refresh_token, token_expires_at, current_item_type, current_item_id, current_item_name, current_artist_name, current_image_url, current_external_url, is_playing, playback_updated_at) VALUES (?, 'test-user', 'invalid-test-token', 'invalid-test-refresh-token', DATE_ADD(NOW(), INTERVAL 1 HOUR), 'track', '0123456789012345678901', 'Test privacy track', 'Test artist', 'https://images.example.invalid/test.jpg', 'https://open.spotify.com/track/0123456789012345678901', 1, DATE_ADD(NOW(), INTERVAL 1 MINUTE))");
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    $statement = mysqli_prepare($conn, "INSERT INTO steam_connections (user_id, steam_id, persona_name, profile_url, current_game_id, current_game_name, current_game_started_at, activity_updated_at) VALUES (?, '76561198000000000', 'Test player', 'https://steamcommunity.com/profiles/76561198000000000', '440', 'Test privacy game', NOW(), DATE_ADD(NOW(), INTERVAL 1 MINUTE))");
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/notifications.php');
    $notificationData = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && in_array($messageNotificationId, array_column($notificationData['notifications'] ?? [], 'id'), true), 'Mutual friends can see message notifications.');

    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/message-updates.php');
    $messageUpdates = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && ($messageUpdates['totalUnread'] ?? -1) === 1, 'Mutual-friend message polling returns the unread message count.');
    checkMessageVisibilityTest(($messageUpdates['latestIncomingId'] ?? 0) === $testMessageId, 'Mutual-friend message polling includes the incoming message.');

    $statement = mysqli_prepare($conn, 'DELETE FROM friends WHERE user_id = ? AND friend_id = ?');
    mysqli_stmt_bind_param($statement, 'ii', $targetId, $viewerId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/notifications.php');
    $notificationData = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && !in_array($messageNotificationId, array_column($notificationData['notifications'] ?? [], 'id'), true) && ($notificationData['unreadTotal'] ?? -1) === 0, 'Message notifications and unread count disappear when mutual friendship ends.');
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/message-updates.php');
    $messageUpdates = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && ($messageUpdates['latestIncomingId'] ?? -1) === 0 && ($messageUpdates['senders'] ?? null) === [], 'Message polling omits data when mutual friendship ends.');

    $statement = mysqli_prepare($conn, 'INSERT INTO friends (user_id, friend_id) VALUES (?, ?)');
    mysqli_stmt_bind_param($statement, 'ii', $targetId, $viewerId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    $privateStatus = 'private-status-' . $suffix;
    $statement = mysqli_prepare($conn, "UPDATE users SET status_text = ?, custom_status_audience = 'none', spotify_status_audience = 'none', steam_status_audience = 'none' WHERE id = ?");
    mysqli_stmt_bind_param($statement, 'si', $privateStatus, $targetId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/profile-social-activity.php?user=' . $targetId);
    $activity = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && ($activity['status'] ?? null) === '', 'Friend activity endpoint hides a custom status set to No one.');
    checkMessageVisibilityTest(($activity['music'] ?? null) === null && ($activity['game'] ?? null) === null, 'Friend activity endpoint hides Spotify and Steam activity set to No one.');
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/pages/messages.php?user=' . $targetId);
    checkMessageVisibilityTest($status === 200 && !str_contains($body, $privateStatus), 'Messages page loads for a mutual friend and hides a custom status set to No one.');
    [$status, $body] = requestMessageVisibilityTest($strangerCookie, '/profile-social-activity.php?user=' . $targetId);
    $activity = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && ($activity['status'] ?? null) === '', 'Stranger activity endpoint hides a custom status set to No one.');
    checkMessageVisibilityTest(($activity['music'] ?? null) === null && ($activity['game'] ?? null) === null, 'Stranger activity endpoint hides Spotify and Steam activity set to No one.');
    [$status, $body] = requestMessageVisibilityTest($strangerCookie, '/pages/messages.php?user=' . $targetId);
    checkMessageVisibilityTest($status === 403, 'A non-friend cannot open the target conversation in Messages.');

    $statement = mysqli_prepare($conn, "UPDATE users SET custom_status_audience = 'friends', spotify_status_audience = 'friends', steam_status_audience = 'friends' WHERE id = ?");
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/profile-social-activity.php?user=' . $targetId);
    $activity = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && ($activity['status'] ?? null) === $privateStatus, 'Friend activity endpoint shows a custom status shared with friends.');
    checkMessageVisibilityTest(($activity['music']['name'] ?? null) === 'Test privacy track' && ($activity['game']['name'] ?? null) === 'Test privacy game', 'Friend activity endpoint shows Spotify and Steam activity shared with friends.');
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/pages/messages.php?user=' . $targetId);
    checkMessageVisibilityTest($status === 200 && str_contains($body, $privateStatus), 'Messages conversation profile shows a custom status shared with friends.');
    [$status, $body] = requestMessageVisibilityTest($strangerCookie, '/profile-social-activity.php?user=' . $targetId);
    $activity = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && ($activity['status'] ?? null) === '', 'Stranger activity endpoint hides a friends-only custom status.');
    checkMessageVisibilityTest(($activity['music'] ?? null) === null && ($activity['game'] ?? null) === null, 'Stranger activity endpoint hides friends-only Spotify and Steam activity.');

    $statement = mysqli_prepare($conn, "UPDATE users SET custom_status_audience = 'public', spotify_status_audience = 'public', steam_status_audience = 'public' WHERE id = ?");
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, $body] = requestMessageVisibilityTest($strangerCookie, '/profile-social-activity.php?user=' . $targetId);
    $activity = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && ($activity['status'] ?? null) === $privateStatus, 'Stranger activity endpoint shows a public custom status.');
    checkMessageVisibilityTest(($activity['music']['name'] ?? null) === 'Test privacy track' && ($activity['game']['name'] ?? null) === 'Test privacy game', 'Stranger activity endpoint shows public Spotify and Steam activity.');

    foreach ([[$targetId, $viewerId], [$viewerId, $targetId]] as [$blockerId, $blockedId]) {
        $statement = mysqli_prepare($conn, 'INSERT INTO user_blocks (blocker_id, blocked_id) VALUES (?, ?)');
        mysqli_stmt_bind_param($statement, 'ii', $blockerId, $blockedId);
        mysqli_stmt_execute($statement);
        mysqli_stmt_close($statement);

        [$status] = requestMessageVisibilityTest($viewerCookie, '/activity-status.php?user=' . $targetId);
        checkMessageVisibilityTest($status === 404, 'Activity status is hidden when either participant blocks the other.');
        [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/profile-social-activity.php?user=' . $targetId);
        checkMessageVisibilityTest($status === 404, 'Profile social activity is hidden when either participant blocks the other.');
        [$status] = requestMessageVisibilityTest($viewerCookie, '/pages/profile.php?id=' . $targetId);
        checkMessageVisibilityTest($status === 404, 'A blocked user’s profile is unavailable in either block direction.');
        [$status] = requestMessageVisibilityTest($viewerCookie, '/pages/messages.php?user=' . $targetId);
        checkMessageVisibilityTest($status === 403, 'Messages page refuses a conversation when either participant blocks the other.');
        [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/message-updates.php');
        $messageUpdates = json_decode($body, true);
        checkMessageVisibilityTest($status === 200 && ($messageUpdates['latestIncomingId'] ?? -1) === 0 && ($messageUpdates['senders'] ?? null) === [], 'Message polling omits data when either participant blocks the other.');
        [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/notifications.php');
        $notificationData = json_decode($body, true);
        checkMessageVisibilityTest($status === 200 && !in_array($messageNotificationId, array_column($notificationData['notifications'] ?? [], 'id'), true), 'Notifications hide the blocked participant.');
        [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/pages/search.php?format=json&q=' . rawurlencode($targetName));
        $searchData = json_decode($body, true);
        checkMessageVisibilityTest($status === 200 && !in_array($targetId, array_column($searchData['users'] ?? [], 'id'), true), 'Search omits a user when either participant blocks the other.');

        $statement = mysqli_prepare($conn, 'DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?');
        mysqli_stmt_bind_param($statement, 'ii', $blockerId, $blockedId);
        mysqli_stmt_execute($statement);
        mysqli_stmt_close($statement);
    }
} catch (Throwable $exception) {
    $failure = $exception->getMessage();
} finally {
    try {
        if ($conn instanceof mysqli) {
            if ($viewerId > 0 && $targetId > 0 && $strangerId > 0) {
                $statement = mysqli_prepare($conn, 'DELETE FROM users WHERE id IN (?, ?, ?) AND username IN (?, ?, ?)');
                mysqli_stmt_bind_param($statement, 'iiisss', $viewerId, $targetId, $strangerId, $viewerName, $targetName, $strangerName);
                mysqli_stmt_execute($statement);
                mysqli_stmt_close($statement);
            } else {
                foreach ([[$viewerName, $viewerEmail], [$targetName, $targetEmail], [$strangerName, $strangerEmail]] as [$username, $email]) {
                    $statement = mysqli_prepare($conn, 'DELETE FROM users WHERE username = ? AND email = ?');
                    mysqli_stmt_bind_param($statement, 'ss', $username, $email);
                    mysqli_stmt_execute($statement);
                    mysqli_stmt_close($statement);
                }
            }
            echo "CLEANUP Disposable accounts and friendship rows removed.\n";
            mysqli_close($conn);
        }
    } catch (Throwable $cleanupError) {
        $failure = ($failure ? $failure . '; ' : '') . 'Cleanup failed: ' . $cleanupError->getMessage();
    }

    foreach ([$viewerCookie, $targetCookie, $strangerCookie] as $cookieJar) {
        if (is_file($cookieJar)) {
            unlink($cookieJar);
        }
    }
}

if ($failure !== null) {
    fwrite(STDERR, "FAIL {$failure}\n");
    exit(1);
}

echo "Message status visibility HTTP test passed ({$checks} checks).\n";
