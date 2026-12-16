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

function requestMessageVisibilityTest(string $cookieJar, string $path, ?array $data = null, bool $includeHeaders = false): array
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

    return $includeHeaders
        ? [$status, substr($response, $headerSize), substr($response, 0, $headerSize)]
        : [$status, substr($response, $headerSize)];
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
    $statement = mysqli_prepare($conn, 'INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)');
    $messageContent = 'temporary visibility test message';
    mysqli_stmt_bind_param($statement, 'iis', $targetId, $viewerId, $messageContent);
    mysqli_stmt_execute($statement);
    $testMessageId = (int) mysqli_insert_id($conn);
    mysqli_stmt_close($statement);
    $statement = mysqli_prepare($conn, "INSERT INTO notifications (recipient_id, actor_id, type, entity_id, dedupe_key) VALUES (?, ?, 'message', ?, ?)");
    mysqli_stmt_bind_param($statement, 'iiis', $viewerId, $targetId, $testMessageId, $notificationKey);
    mysqli_stmt_execute($statement);
    $messageNotificationId = (int) mysqli_insert_id($conn);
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

    $sharedSteamId = '76561198000000000';
    $statement = mysqli_prepare($conn, "INSERT INTO steam_connections (user_id, steam_id, persona_name, profile_url, avatar_url) VALUES (?, ?, 'Shared test player', 'https://steamcommunity.com/profiles/76561198000000000', NULL)");
    mysqli_stmt_bind_param($statement, 'is', $viewerId, $sharedSteamId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    $statement = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM steam_connections WHERE steam_id = ? AND user_id IN (?, ?)');
    mysqli_stmt_bind_param($statement, 'sii', $sharedSteamId, $viewerId, $targetId);
    mysqli_stmt_execute($statement);
    $sharedSteamAccounts = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total'];
    mysqli_stmt_close($statement);
    checkMessageVisibilityTest($sharedSteamAccounts === 2, 'The same Steam account can be connected to two NexusSpace accounts.');

    [$status, $viewerSettingsHtml] = requestMessageVisibilityTest($viewerCookie, '/pages/settings.php');
    [$targetSettingsStatus, $targetSettingsHtml] = requestMessageVisibilityTest($targetCookie, '/pages/settings.php');
    if ($status !== 200 || $targetSettingsStatus !== 200
        || !preg_match('/data-settings-token="([a-f0-9]{64})"/', $viewerSettingsHtml, $viewerSettingsToken)
        || !preg_match('/data-settings-token="([a-f0-9]{64})"/', $targetSettingsHtml, $targetSettingsToken)) {
        throw new RuntimeException('Account settings pages or CSRF tokens unavailable.');
    }
    [$status] = requestMessageVisibilityTest($viewerCookie, '/pages/settings.php', [
        'action' => 'disconnect_steam', 'token' => $viewerSettingsToken[1], 'user_id' => (string) $targetId,
    ]);
    $statement = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM steam_connections WHERE user_id = ?');
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    $targetSteamConnectionCount = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total'];
    mysqli_stmt_close($statement);
    checkMessageVisibilityTest($status === 302 && $targetSteamConnectionCount === 1, 'Disconnecting a shared Steam account removes only the signed-in user’s connection.');
    [$status] = requestMessageVisibilityTest($viewerCookie, '/pages/settings.php', [
        'action' => 'disconnect_spotify', 'token' => $viewerSettingsToken[1], 'user_id' => (string) $targetId,
    ]);
    $statement = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM spotify_connections WHERE user_id = ?');
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    $targetSpotifyConnectionCount = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total'];
    mysqli_stmt_close($statement);
    checkMessageVisibilityTest($status === 302 && $targetSpotifyConnectionCount === 1, 'Spotify disconnect ignores another account’s submitted user ID.');

    [$status, $targetDashboard] = requestMessageVisibilityTest($targetCookie, '/');
    if ($status !== 200 || !preg_match('/data-security-csrf="([a-f0-9]{64})"/', $targetDashboard, $providerCsrf)) {
        throw new RuntimeException('Dashboard provider connection controls or CSRF token unavailable.');
    }
    foreach ([['spotify', '/pages/spotify-connect.php', 'spotify_oauth_requests'], ['steam', '/pages/steam-connect.php', 'steam_auth_requests']] as [$provider, $path, $table]) {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            [$status, , $headers] = requestMessageVisibilityTest($targetCookie, $path, ['csrf_token' => $providerCsrf[1]], true);
        }
        preg_match('/^Location:\s*(\S+)/mi', $headers, $locationMatch);
        $redirectParts = parse_url($locationMatch[1] ?? '');
        $redirectTarget = strtolower((string) ($redirectParts['host'] ?? '')) . (string) ($redirectParts['path'] ?? '');
        $providerRedirect = $provider === 'spotify'
            ? $redirectTarget === 'accounts.spotify.com/authorize'
            : $redirectTarget === 'steamcommunity.com/openid/login';
        $statement = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM {$table} WHERE user_id = ? AND expires_at > UTC_TIMESTAMP()");
        mysqli_stmt_bind_param($statement, 'i', $targetId);
        mysqli_stmt_execute($statement);
        $pendingProviderConnections = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total'];
        mysqli_stmt_close($statement);
        checkMessageVisibilityTest($status === 302 && $providerRedirect && $pendingProviderConnections >= 2, "{$provider} connect/reconnect preserves multiple live, session-bound OAuth requests (destination {$redirectTarget}).");
    }
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/notifications.php');
    $notificationData = json_decode($body, true);
    $messageNotification = array_values(array_filter($notificationData['notifications'] ?? [],
        static fn(array $notification): bool => (int) ($notification['id'] ?? 0) === $messageNotificationId))[0] ?? null;
    checkMessageVisibilityTest($status === 200 && is_array($messageNotification)
        && ($messageNotification['url'] ?? '') === 'pages/messages.php?user=' . $targetId,
        'Mutual friends can see message notifications with a destination to that conversation.');
    $statement = mysqli_prepare($conn, 'UPDATE messages SET deleted_at = NOW(6) WHERE id = ? AND sender_id = ? AND receiver_id = ?');
    mysqli_stmt_bind_param($statement, 'iii', $testMessageId, $targetId, $viewerId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/notifications.php');
    $notificationData = json_decode($body, true);
    checkMessageVisibilityTest($status === 200 && !in_array($messageNotificationId, array_column($notificationData['notifications'] ?? [], 'id'), true),
        'Notifications for deleted messages are omitted.');
    $statement = mysqli_prepare($conn, 'UPDATE messages SET deleted_at = NULL WHERE id = ? AND sender_id = ? AND receiver_id = ?');
    mysqli_stmt_bind_param($statement, 'iii', $testMessageId, $targetId, $viewerId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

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
    $statement = mysqli_prepare($conn, 'UPDATE users SET status_text = ? WHERE id = ?');
    mysqli_stmt_bind_param($statement, 'si', $privateStatus, $targetId);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
    $statusFields = ['custom' => 'custom_status_audience', 'spotify' => 'spotify_status_audience', 'steam' => 'steam_status_audience'];
    $activityFields = ['custom' => 'status', 'spotify' => 'music', 'steam' => 'game'];
    $expectedActivity = ['custom' => $privateStatus, 'spotify' => 'Test privacy track', 'steam' => 'Test privacy game'];
    [$status, $targetDashboard] = requestMessageVisibilityTest($targetCookie, '/');
    if ($status !== 200 || !preg_match('/data-status-visibility-csrf="([a-f0-9]{64})"/', $targetDashboard, $visibilityToken)) {
        throw new RuntimeException('Dashboard status visibility controls or CSRF token unavailable.');
    }
    $setStatusAudience = static function (string $type, string $audience) use ($targetCookie, $visibilityToken): void {
        [$status, $body] = requestMessageVisibilityTest($targetCookie, '/status-visibility.php', [
            'csrf_token' => $visibilityToken[1], 'type' => $type, 'audience' => $audience,
        ]);
        $result = json_decode($body, true);
        checkMessageVisibilityTest($status === 200 && ($result['ok'] ?? false) && ($result['audience'] ?? '') === $audience,
            "Owner can independently set {$type} visibility to {$audience}.");
    };
    $readActivityValue = static function (array $activity, string $type): mixed {
        $field = ['custom' => 'status', 'spotify' => 'music', 'steam' => 'game'][$type];
        return $type === 'custom' ? ($activity[$field] ?? '') : ($activity[$field]['name'] ?? null);
    };

    foreach ($statusFields as $type => $column) {
        foreach (['none', 'friends'] as $audience) {
            $setStatusAudience($type, $audience);
            foreach ([['owner', $targetCookie, true], ['friend', $viewerCookie, $audience !== 'none'], ['stranger', $strangerCookie, false]] as [$viewerType, $cookie, $shouldSee]) {
                [$status, $body] = requestMessageVisibilityTest($cookie, '/profile-social-activity.php?user=' . $targetId);
                $activity = json_decode($body, true);
                checkMessageVisibilityTest($status === 200 && $readActivityValue(is_array($activity) ? $activity : [], $type) === ($shouldSee ? $expectedActivity[$type] : ($type === 'custom' ? '' : null)),
                    ucfirst($viewerType) . " sees {$type} activity according to the {$audience} audience.");
            }
        }
    }
    $setStatusAudience('custom', 'none');
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/pages/messages.php?user=' . $targetId);
    checkMessageVisibilityTest($status === 200 && !str_contains($body, $privateStatus), 'Messages page hides a custom status set to No one.');
    $setStatusAudience('custom', 'friends');
    [$status, $body] = requestMessageVisibilityTest($viewerCookie, '/pages/messages.php?user=' . $targetId);
    checkMessageVisibilityTest($status === 200 && str_contains($body, $privateStatus), 'Messages page shows a custom status shared with friends.');
    [$status] = requestMessageVisibilityTest($strangerCookie, '/pages/messages.php?user=' . $targetId);
    checkMessageVisibilityTest($status === 403, 'A non-friend cannot open the target conversation in Messages.');

    foreach ([[$targetId, $viewerId], [$viewerId, $targetId]] as [$blockerId, $blockedId]) {
        $statement = mysqli_prepare($conn, 'INSERT INTO user_blocks (blocker_id, blocked_id) VALUES (?, ?)');
        mysqli_stmt_bind_param($statement, 'ii', $blockerId, $blockedId);
        mysqli_stmt_execute($statement);
        mysqli_stmt_close($statement);

        [$status] = requestMessageVisibilityTest($viewerCookie, '/activity-status.php?user=' . $targetId);
        checkMessageVisibilityTest($status === 404, 'Activity status is hidden when either participant blocks the other.');
        foreach ($statusFields as $type => $column) {
            $statement = mysqli_prepare($conn, "UPDATE users SET {$column} = 'public' WHERE id = ?");
            mysqli_stmt_bind_param($statement, 'i', $targetId);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
            [$status] = requestMessageVisibilityTest($viewerCookie, '/profile-social-activity.php?user=' . $targetId);
            checkMessageVisibilityTest($status === 404, ucfirst($type) . ' activity remains unavailable when either participant blocks the other.');
        }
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

    [$status] = requestMessageVisibilityTest($targetCookie, '/pages/settings.php', [
        'action' => 'disconnect_steam', 'token' => $targetSettingsToken[1],
    ]);
    $statement = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM steam_connections WHERE user_id = ?');
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    $targetSteamConnectionCount = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total'];
    mysqli_stmt_close($statement);
    checkMessageVisibilityTest($status === 302 && $targetSteamConnectionCount === 0, 'A user can disconnect their own Steam connection.');
    [$status] = requestMessageVisibilityTest($targetCookie, '/pages/settings.php', [
        'action' => 'disconnect_spotify', 'token' => $targetSettingsToken[1],
    ]);
    $statement = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM spotify_connections WHERE user_id = ?');
    mysqli_stmt_bind_param($statement, 'i', $targetId);
    mysqli_stmt_execute($statement);
    $targetSpotifyConnectionCount = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total'];
    mysqli_stmt_close($statement);
    checkMessageVisibilityTest($status === 302 && $targetSpotifyConnectionCount === 0, 'A user can disconnect their own Spotify connection.');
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
