<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/output.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/spotify.php';
require_once __DIR__ . '/../includes/steam.php';

$currentUserId = (int) $_SESSION['user_id'];
$_SESSION['settings_token'] ??= bin2hex(random_bytes(32));
$settingsToken = (string) $_SESSION['settings_token'];
$securityToken = securityCsrfToken();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'disconnect_steam') {
    $token = $_POST['token'] ?? '';
    if (!is_string($token) || !hash_equals($settingsToken, $token)) {
        http_response_code(403);
        $error = 'Please refresh the page and try again.';
    } else {
        try {
            $statement = mysqli_prepare($conn, 'DELETE FROM steam_connections WHERE user_id = ?');
            mysqli_stmt_bind_param($statement, 'i', $currentUserId);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
            header('Location: settings.php?steam=disconnected');
            exit;
        } catch (Throwable $exception) {
            logSafeException($exception, 'Steam disconnect');
            http_response_code(500);
            $error = 'Steam could not be disconnected. Please try again.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'disconnect_spotify') {
    $token = $_POST['token'] ?? '';
    if (!is_string($token) || !hash_equals($settingsToken, $token)) {
        http_response_code(403);
        $error = 'Please refresh the page and try again.';
    } else {
        $transactionActive = false;
        try {
            mysqli_begin_transaction($conn);
            $transactionActive = true;
            $statement = mysqli_prepare($conn, 'DELETE FROM spotify_connections WHERE user_id = ?');
            mysqli_stmt_bind_param($statement, 'i', $currentUserId);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
            $statement = mysqli_prepare($conn, 'UPDATE users SET spotify_track_id = NULL, profile_song_name = NULL, profile_song_artist = NULL, profile_song_image_url = NULL, profile_song_url = NULL WHERE id = ?');
            mysqli_stmt_bind_param($statement, 'i', $currentUserId);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
            mysqli_commit($conn);
            $transactionActive = false;
            header('Location: settings.php?spotify=disconnected');
            exit;
        } catch (Throwable $exception) {
            if ($transactionActive) {
                try {
                    mysqli_rollback($conn);
                } catch (Throwable $rollbackException) {
                    logSafeException($rollbackException, 'Spotify disconnect rollback');
                }
            }
            logSafeException($exception, 'Spotify disconnect');
            http_response_code(500);
            $error = 'Spotify could not be disconnected. Please try again.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unblock') {
    $token = $_POST['token'] ?? '';
    $blockedUserId = filter_var($_POST['user_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

    if (!is_string($token) || !hash_equals($settingsToken, $token)) {
        http_response_code(403);
        $error = 'Please refresh the page and try again.';
    } elseif (!$blockedUserId || $blockedUserId === $currentUserId) {
        http_response_code(422);
        $error = 'Choose a valid blocked user.';
    } else {
        try {
            $statement = mysqli_prepare($conn, 'DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?');
            mysqli_stmt_bind_param($statement, 'ii', $currentUserId, $blockedUserId);
            mysqli_stmt_execute($statement);
            $unblocked = mysqli_stmt_affected_rows($statement) === 1;
            mysqli_stmt_close($statement);

            if ($unblocked) {
                header('Location: settings.php?unblocked=1');
                exit;
            }

            http_response_code(404);
            $error = 'That user is not in your blocked list.';
        } catch (Throwable $exception) {
            logSafeException($exception, 'Unblock user');
            http_response_code(500);
            $error = 'That user could not be unblocked. Please try again.';
        }
    }
}

session_write_close();

$blockedUsers = [];
$spotifyConnection = null;
$spotifyScopes = [];
$spotifyNeedsReconnect = false;
$profileSongId = '';
$steamConnection = null;
$steamProfileUrl = null;
try {
    $statement = mysqli_prepare($conn, 'SELECT u.id, u.username, u.avatar_path, b.created_at FROM user_blocks b JOIN users u ON u.id = b.blocked_id WHERE b.blocker_id = ? ORDER BY b.created_at DESC, u.username, u.id');
    mysqli_stmt_bind_param($statement, 'i', $currentUserId);
    mysqli_stmt_execute($statement);
    $blockedUsers = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
    mysqli_stmt_close($statement);

    $statement = mysqli_prepare($conn, 'SELECT spotify_user_id, display_name, scopes, is_playing, playback_updated_at FROM spotify_connections WHERE user_id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'i', $currentUserId);
    mysqli_stmt_execute($statement);
    $spotifyConnection = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: null;
    mysqli_stmt_close($statement);
    $spotifyScopes = $spotifyConnection ? (preg_split('/\s+/', trim((string) $spotifyConnection['scopes'])) ?: []) : [];
    $spotifyNeedsReconnect = $spotifyConnection && array_diff(preg_split('/\s+/', SPOTIFY_SCOPES) ?: [], $spotifyScopes);
    $statement = mysqli_prepare($conn, 'SELECT spotify_track_id FROM users WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'i', $currentUserId);
    mysqli_stmt_execute($statement);
    $profileSongRow = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: [];
    mysqli_stmt_close($statement);
    $profileSongId = preg_match('/^[A-Za-z0-9]{22}$/', (string) ($profileSongRow['spotify_track_id'] ?? ''))
        ? (string) $profileSongRow['spotify_track_id']
        : '';
} catch (Throwable $exception) {
    logSafeException($exception, 'Settings data load');
    http_response_code(500);
    $error = 'Settings could not be loaded. Please try again.';
}

$spotifyNotices = [
    'connected' => 'Spotify connected. Your current track can now appear on your dashboard.',
    'disconnected' => 'Spotify disconnected.',
    'denied' => 'Spotify connection was cancelled.',
    'invalid' => 'That Spotify connection attempt expired. Please try again.',
    'failed' => 'Spotify could not complete account linking. Check the Client ID, Client Secret, and callback URL in your Spotify app settings.',
    'unavailable' => 'Spotify could not be reached. Check your connection and try again.',
    'not-configured' => 'Spotify needs to be configured before it can be connected.',
    'rate-limited' => 'Too many Spotify connection attempts. Wait an hour before trying again.',
];
$spotifyNotice = $spotifyNotices[$_GET['spotify'] ?? ''] ?? '';

try {
    $statement = mysqli_prepare($conn, 'SELECT steam_id, persona_name, profile_url FROM steam_connections WHERE user_id = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'i', $currentUserId);
    mysqli_stmt_execute($statement);
    $steamConnection = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: null;
    mysqli_stmt_close($statement);
    $steamProfileUrl = steamSafeProfileUrl(is_string($steamConnection['profile_url'] ?? null) ? $steamConnection['profile_url'] : null);
} catch (Throwable $exception) {
    logSafeException($exception, 'Settings Steam data load');
    http_response_code(500);
    $error = 'Settings could not be loaded. Please try again.';
}

$steamNotices = [
    'connected' => 'Steam connected. Open games can now appear on your dashboard.',
    'disconnected' => 'Steam disconnected.',
    'cancelled' => 'Steam sign-in was cancelled.',
    'invalid' => 'That Steam sign-in attempt expired. Please try again.',
    'failed' => 'Steam could not verify the sign-in. Check your Web API key and configured site URL, then try again.',
    'unavailable' => 'Steam could not be reached. Check your connection and try again.',
    'not-configured' => 'Steam needs to be configured before accounts can be connected.',
    'rate-limited' => 'Too many Steam connection attempts. Wait an hour before trying again.',
];
$steamNotice = $steamNotices[$_GET['steam'] ?? ''] ?? '';
?>
<!doctype html>
<html lang="en" data-site-theme-user="<?= $currentUserId ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="../assets/images/nexusspace-favicon.png?v=<?= filemtime(__DIR__ . '/../assets/images/nexusspace-favicon.png') ?>">
    <title>Settings &middot; NexusSpace</title>
    <script src="../assets/js/site-theme.js?v=<?= filemtime(__DIR__ . '/../assets/js/site-theme.js') ?>"></script>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    <script src="../assets/js/settings.js?v=<?= filemtime(__DIR__ . '/../assets/js/settings.js') ?>" defer></script>
    <script src="../assets/js/spotify-profile-song.js?v=<?= filemtime(__DIR__ . '/../assets/js/spotify-profile-song.js') ?>" defer></script>
    <script src="../assets/js/activity.js?v=<?= filemtime(__DIR__ . '/../assets/js/activity.js') ?>" defer></script>
</head>
<body data-activity-endpoint="../activity-ping.php" data-security-csrf="<?= htmlspecialchars($securityToken, ENT_QUOTES, 'UTF-8') ?>" data-spotify-profile-song-endpoint="../spotify-profile-song.php" data-settings-token="<?= htmlspecialchars($settingsToken, ENT_QUOTES, 'UTF-8') ?>">
    <main class="card settings-page">
        <header class="settings-header">
            <a href="../index.php" aria-label="Back to dashboard" title="Back to dashboard">&larr;</a>
            <h1>Settings</h1>
        </header>

        <?php if (isset($_GET['unblocked'])): ?>
            <p class="settings-notice" role="status">User unblocked. Your previous friendship, requests, messages, and visible content have been restored.</p>
        <?php endif; ?>
        <?php if ($spotifyNotice !== ''): ?>
            <p class="settings-notice" role="status"><?= htmlspecialchars($spotifyNotice, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($steamNotice !== ''): ?>
            <p class="settings-notice" role="status"><?= htmlspecialchars($steamNotice, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <p class="error-box" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <section class="settings-integration" aria-labelledby="spotify-heading">
            <h2 id="spotify-heading">Spotify</h2>
            <div class="settings-integration-row">
                <div class="settings-integration-copy">
                    <?php if ($spotifyConnection): ?>
                        <strong><?= htmlspecialchars($spotifyConnection['display_name'] ?: $spotifyConnection['spotify_user_id'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <span><?= $spotifyNeedsReconnect ? 'Reconnect to enable all Spotify features.' : 'Connected' ?></span>
                    <?php elseif (spotifyIsConfigured()): ?>
                        <strong>Share what you are listening to</strong>
                        <span>Your current track appears while Spotify is playing.</span>
                    <?php else: ?>
                        <strong>Spotify setup required</strong>
                        <span>Add your Spotify app credentials to the local environment file.</span>
                    <?php endif; ?>
                </div>
                <?php if ($spotifyConnection): ?>
                    <div class="settings-integration-actions">
                        <?php if ($spotifyNeedsReconnect): ?><form method="post" action="spotify-connect.php"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($securityToken, ENT_QUOTES, 'UTF-8') ?>"><button class="spotify-connect-button" type="submit">Reconnect Spotify</button></form><?php endif; ?>
                        <form method="post">
                            <input type="hidden" name="action" value="disconnect_spotify">
                            <input type="hidden" name="token" value="<?= htmlspecialchars($settingsToken, ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit">Disconnect</button>
                        </form>
                    </div>
                <?php elseif (spotifyIsConfigured()): ?>
                    <form method="post" action="spotify-connect.php"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($securityToken, ENT_QUOTES, 'UTF-8') ?>"><button class="spotify-connect-button" type="submit">Connect Spotify</button></form>
                <?php endif; ?>
            </div>
            <?php if ($spotifyConnection): ?>
                <div class="spotify-profile-song-picker" data-spotify-profile-song-picker data-track-id="<?= htmlspecialchars($profileSongId, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="spotify-profile-song-heading">
                        <div>
                            <strong>Profile song</strong>
                        </div>
                        <button type="button" data-profile-song-remove<?= $profileSongId !== '' ? '' : ' hidden' ?>>Remove</button>
                    </div>
                    <div class="spotify-profile-song-current" data-profile-song-current<?= $profileSongId !== '' ? '' : ' hidden' ?>>
                        <iframe<?= $profileSongId !== '' ? ' src="https://open.spotify.com/embed/track/' . rawurlencode($profileSongId) . '?utm_source=generator&amp;theme=0"' : '' ?> title="Selected Spotify profile song" width="100%" height="80" loading="lazy" allow="clipboard-write; encrypted-media; fullscreen; picture-in-picture" data-profile-song-embed></iframe>
                    </div>
                    <form class="spotify-profile-song-search" role="search" data-profile-song-search-form>
                        <label for="spotify-profile-song-search">Find a song</label>
                        <span>
                            <input id="spotify-profile-song-search" type="search" minlength="2" maxlength="100" autocomplete="off" placeholder="Song or artist" data-profile-song-search required>
                            <button type="submit">Search</button>
                        </span>
                    </form>
                    <p class="spotify-profile-song-status" role="status" aria-live="polite" data-profile-song-status></p>
                    <ul class="spotify-profile-song-results" data-profile-song-results hidden></ul>
                </div>
            <?php endif; ?>
        </section>

        <section class="settings-integration" aria-labelledby="steam-heading">
            <h2 id="steam-heading">Steam</h2>
            <?php if ($steamConnection): ?>
                <div class="settings-integration-row">
                    <div class="settings-integration-copy">
                        <strong><?= htmlspecialchars($steamConnection['persona_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <?php if ($steamProfileUrl !== null): ?><a href="<?= htmlspecialchars($steamProfileUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">View Steam profile</a><?php endif; ?>
                    </div>
                    <form method="post">
                        <input type="hidden" name="action" value="disconnect_steam">
                        <input type="hidden" name="token" value="<?= htmlspecialchars($settingsToken, ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit">Disconnect</button>
                    </form>
                </div>
            <?php elseif (steamIsConfigured()): ?>
                <div class="settings-integration-row">
                    <div class="settings-integration-copy">
                        <strong>Verify your Steam account</strong>
                        <span>Steam signs you in and returns only your verified SteamID.</span>
                    </div>
                    <form method="post" action="steam-connect.php"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($securityToken, ENT_QUOTES, 'UTF-8') ?>"><button class="spotify-connect-button" type="submit">Sign in with Steam</button></form>
                </div>
            <?php else: ?>
                <div class="settings-integration-copy">
                    <strong>Steam setup required</strong>
                    <span>Add the server's Steam Web API key to the local environment file.</span>
                </div>
            <?php endif; ?>
        </section>

        <section class="blocked-users" aria-labelledby="blocked-users-heading">
            <h2 id="blocked-users-heading">Blocked users</h2>
            <?php if (!$blockedUsers): ?>
                <p>You have not blocked anyone.</p>
            <?php else: ?>
                <ul>
                    <?php foreach ($blockedUsers as $blockedUser): ?>
                        <?php
                        $avatarPath = safeLocalAvatarPath(is_string($blockedUser['avatar_path'] ?? null) ? $blockedUser['avatar_path'] : null, '../');
                        ?>
                        <li>
                            <span class="blocked-user-identity">
                                <span class="mini-avatar" aria-hidden="true">
                                    <span><?= htmlspecialchars(mb_strtoupper(mb_substr($blockedUser['username'], 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php if ($avatarPath !== ''): ?><img src="<?= htmlspecialchars($avatarPath, ENT_QUOTES, 'UTF-8') ?>" alt=""><?php endif; ?>
                                </span>
                                <strong><?= htmlspecialchars($blockedUser['username'], ENT_QUOTES, 'UTF-8') ?></strong>
                            </span>
                            <form method="post" data-unblock-form>
                                <input type="hidden" name="action" value="unblock">
                                <input type="hidden" name="token" value="<?= htmlspecialchars($settingsToken, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="user_id" value="<?= (int) $blockedUser['id'] ?>">
                                <button type="submit">Unblock</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="settings-account" aria-labelledby="settings-account-heading">
            <h2 id="settings-account-heading">Account</h2>
            <form method="post" action="../logout.php"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($securityToken, ENT_QUOTES, 'UTF-8') ?>"><button class="settings-logout" type="submit">
                <img src="../assets/images/logout-door.png" alt="" aria-hidden="true">
                <span>Log out</span>
            </button></form>
        </section>
    </main>
</body>
</html>
