<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Sign in required.']);
    exit;
}

require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/steam.php';
require_once __DIR__ . '/includes/spotify.php';

try {
$currentUserId = (int) $_SESSION['user_id'];
// Polling may call external providers, so release the session before database
// reads and Steam refresh work begin.
session_write_close();
if (!consumeSecurityRateLimit($conn, 'profile_activity', (string) $currentUserId, 60, 60)) {
    header('Retry-After: 60');
    http_response_code(429);
    echo json_encode(['error' => 'Profile activity refresh is temporarily limited.']);
    exit;
}

$profileUserId = filter_var($_GET['user'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
if (!$profileUserId) {
    http_response_code(422);
    echo json_encode(['error' => 'Choose a valid profile.']);
    exit;
}

$statement = mysqli_prepare($conn, 'SELECT u.username, u.status_text, u.custom_status_audience, u.spotify_status_audience, u.steam_status_audience, s.current_game_id, s.current_game_name, s.current_game_started_at, TIMESTAMPDIFF(SECOND, s.activity_updated_at, NOW()) AS game_activity_age_seconds, p.current_item_id, p.current_item_name, p.current_artist_name, p.current_image_url, p.current_external_url, p.is_playing, TIMESTAMPDIFF(SECOND, p.playback_updated_at, NOW()) AS music_activity_age_seconds FROM users u LEFT JOIN steam_connections s ON s.user_id = u.id LEFT JOIN spotify_connections p ON p.user_id = u.id WHERE u.id = ? AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = u.id) OR (b.blocker_id = u.id AND b.blocked_id = ?)) LIMIT 1');
mysqli_stmt_bind_param($statement, 'iii', $profileUserId, $currentUserId, $currentUserId);
mysqli_stmt_execute($statement);
$activity = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));
mysqli_stmt_close($statement);

if (!$activity) {
    http_response_code(404);
    echo json_encode(['error' => 'Profile not found.']);
    exit;
}

$viewerIsFriend = false;
if ($currentUserId !== $profileUserId) {
    $statement = mysqli_prepare($conn, 'SELECT f.id FROM friends f WHERE f.user_id = ? AND f.friend_id = ? AND EXISTS (SELECT 1 FROM friends reciprocal WHERE reciprocal.user_id = ? AND reciprocal.friend_id = ?) LIMIT 1');
    mysqli_stmt_bind_param($statement, 'iiii', $currentUserId, $profileUserId, $profileUserId, $currentUserId);
    mysqli_stmt_execute($statement);
    $viewerIsFriend = mysqli_num_rows(mysqli_stmt_get_result($statement)) > 0;
    mysqli_stmt_close($statement);
}
$statusIsVisible = static function (string $audience) use ($currentUserId, $profileUserId, $viewerIsFriend): bool {
    return $currentUserId === $profileUserId || $audience === 'public' || ($audience === 'friends' && $viewerIsFriend);
};
$steamStatusVisible = $statusIsVisible((string) ($activity['steam_status_audience'] ?? 'friends'));
$customStatusVisible = $statusIsVisible((string) ($activity['custom_status_audience'] ?? 'friends'));
$spotifyStatusVisible = $statusIsVisible((string) ($activity['spotify_status_audience'] ?? 'friends'));

if ($steamStatusVisible && steamIsConfigured()) {
    $statement = mysqli_prepare($conn, 'SELECT steam_id, current_game_id, current_game_started_at, TIMESTAMPDIFF(SECOND, activity_updated_at, NOW()) AS activity_age_seconds FROM steam_connections WHERE user_id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'i', $profileUserId);
    mysqli_stmt_execute($statement);
    $steamConnection = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: null;
    mysqli_stmt_close($statement);

    // The viewer-level limit above does not constrain a popular profile's
    // aggregate provider traffic, so cap Steam refreshes per profile as well.
    if ($steamConnection
        && (int) ($steamConnection['activity_age_seconds'] ?? 999) >= 10
        && consumeSecurityRateLimit($conn, 'steam_profile_target', (string) $profileUserId, 6, 60)) {
        try {
            $player = steamPlayerSummary((string) $steamConnection['steam_id']);
            if ($player) {
                $gameId = trim((string) ($player['gameid'] ?? '')) ?: null;
                $gameName = trim((string) ($player['gameextrainfo'] ?? '')) ?: null;
                $startedAt = null;
                if ($gameId !== null && $gameName !== null) {
                    $startedAt = $gameId === ($steamConnection['current_game_id'] ?? null) && !empty($steamConnection['current_game_started_at'])
                        ? (string) $steamConnection['current_game_started_at']
                        : date('Y-m-d H:i:s');
                }
                $statement = mysqli_prepare($conn, 'UPDATE steam_connections SET current_game_id = ?, current_game_name = ?, current_game_started_at = ?, activity_updated_at = NOW() WHERE user_id = ?');
                mysqli_stmt_bind_param($statement, 'sssi', $gameId, $gameName, $startedAt, $profileUserId);
                mysqli_stmt_execute($statement);
                mysqli_stmt_close($statement);
                $activity['current_game_id'] = $gameId;
                $activity['current_game_name'] = $gameName;
                $activity['current_game_started_at'] = $startedAt;
                $activity['game_activity_age_seconds'] = 0;
            }
        } catch (Throwable $exception) {
            logSafeException($exception, 'Steam profile activity refresh');
            // Keep the last known activity and throttle repeated provider failures.
            $statement = mysqli_prepare($conn, 'UPDATE steam_connections SET activity_updated_at = NOW() WHERE user_id = ?');
            mysqli_stmt_bind_param($statement, 'i', $profileUserId);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
        }
    }
}

$gameId = trim((string) ($activity['current_game_id'] ?? ''));
$gameName = trim((string) ($activity['current_game_name'] ?? ''));
$gameActive = $steamStatusVisible && $gameId !== '' && $gameName !== '' && (int) ($activity['game_activity_age_seconds'] ?? 999) <= 60;
$songName = trim((string) ($activity['current_item_name'] ?? ''));
$artistName = trim((string) ($activity['current_artist_name'] ?? ''));
$musicActive = $spotifyStatusVisible && (int) ($activity['is_playing'] ?? 0) === 1
    && $songName !== ''
    && (int) ($activity['music_activity_age_seconds'] ?? 999) <= 60;
echo json_encode([
    'status' => $customStatusVisible ? trim((string) ($activity['status_text'] ?? '')) : '',
    'music' => $musicActive ? [
        'id' => (string) ($activity['current_item_id'] ?? ''),
        'name' => $songName,
        'artist' => $artistName,
        'image' => spotifySafeHttpsUrl($activity['current_image_url'] ?? null),
        'url' => spotifySafeHttpsUrl($activity['current_external_url'] ?? null, ['open.spotify.com']),
    ] : null,
    'game' => $gameActive ? [
        'name' => $gameName,
        'image' => preg_match('/^\d+$/', $gameId) ? 'https://cdn.akamai.steamstatic.com/steam/apps/' . $gameId . '/header.jpg' : null,
        'elapsed_seconds' => max(0, time() - (strtotime((string) $activity['current_game_started_at']) ?: time())),
    ] : null,
]);
} catch (Throwable $exception) {
    logSafeException($exception, 'Profile social activity');
    http_response_code(500);
    echo json_encode(['error' => 'Profile activity could not be loaded. Please try again.']);
}
