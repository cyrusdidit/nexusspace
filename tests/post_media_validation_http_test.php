<?php

declare(strict_types=1);

// Run against the local NexusSpace server and database:
// php tests/post_media_validation_http_test.php
// Exercises real multipart uploads so PHP marks the temporary files as uploaded.
require __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/post_media.php';

$base = rtrim(getenv('NEXUSSPACE_TEST_URL') ?: 'http://nexusspace.test', '/');
$username = 'upload_regression_' . bin2hex(random_bytes(5));
$email = $username . '@example.invalid';
$password = bin2hex(random_bytes(20));
$cookie = tempnam(sys_get_temp_dir(), 'nexus-upload-validation-');
$temporaryFiles = [];
$userId = 0;
$checks = 0;
$failure = null;

$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
    echo "PASS {$message}\n";
};

$request = static function (string $path, ?array $data = null) use ($base, $cookie): array {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_PROXY => '',
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($data !== null) {
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data]);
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
};

$createUploadFile = static function (string $contents) use (&$temporaryFiles): string {
    $path = tempnam(sys_get_temp_dir(), 'nexus-upload-fixture-');
    if ($path === false || file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException('Could not create an upload fixture.');
    }
    $temporaryFiles[] = $path;
    return $path;
};

$makeForm = static function (string $csrf, string $title, array $files = []): array {
    $data = [
        'action' => 'create_profile_post',
        'csrf_token' => $csrf,
        'title' => $title,
        'content' => '',
        'visibility' => 'friends',
    ];
    foreach ($files as $index => $file) $data["post_media[{$index}]"] = $file;
    return $data;
};

try {
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $statement = mysqli_prepare($conn, 'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)');
    mysqli_stmt_bind_param($statement, 'sss', $username, $email, $passwordHash);
    mysqli_stmt_execute($statement);
    $userId = (int) mysqli_insert_id($conn);
    mysqli_stmt_close($statement);
    $assert($userId > 0, 'Disposable upload-test account created.');

    [$status, $loginPage] = $request('/pages/login.php');
    $assert($status === 200 && preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $loginPage, $loginToken) === 1,
        'Login form and CSRF token are available.');
    [$status] = $request('/pages/login.php', [
        'csrf_token' => $loginToken[1],
        'identity' => $username,
        'password' => $password,
    ]);
    $assert($status === 302, 'Disposable account can authenticate.');

    [$status, $profile] = $request('/pages/profile.php');
    $assert($status === 200 && preg_match('/data-post-csrf="([a-f0-9]{64})"/', $profile, $postToken) === 1,
        'Profile post CSRF token is available.');
    $csrf = $postToken[1];

    $spoofedFile = $createUploadFile('<?php echo "not an image";');
    $spoofedTitle = 'mime-spoof-' . bin2hex(random_bytes(4));
    [$status, $body] = $request('/pages/profile.php', $makeForm($csrf, $spoofedTitle, [
        new CURLFile($spoofedFile, 'image/png', 'photo.png'),
    ]));
    $assert($status === 422 && str_contains($body, 'Upload a JPG, PNG, WebP, GIF, MP4, or WebM file.'),
        'A script payload with an image MIME header is rejected by detected file type.');

    $tooManyTitle = 'too-many-' . bin2hex(random_bytes(4));
    $tooManyFiles = [];
    for ($index = 0; $index < 6; $index++) {
        $path = $createUploadFile('not a supported media file ' . $index);
        $tooManyFiles[] = new CURLFile($path, 'text/plain', 'fixture-' . $index . '.txt');
    }
    [$status, $body] = $request('/pages/profile.php', $makeForm($csrf, $tooManyTitle, $tooManyFiles));
    $assert($status === 422 && str_contains($body, 'Attach up to five media files per post.'),
        'More than five files are rejected before media storage.');

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXioAAAAASUVORK5CYII=', true);
    if (!is_string($png) || getimagesizefromstring($png) === false) {
        throw new RuntimeException('The embedded valid PNG fixture is invalid.');
    }
    $validFile = $createUploadFile($png);
    $validTitle = 'valid-image-' . bin2hex(random_bytes(4));
    [$status] = $request('/pages/profile.php', $makeForm($csrf, $validTitle, [
        new CURLFile($validFile, 'image/png', 'valid.png'),
    ]));
    $assert($status === 302, 'A valid uploaded PNG can still be published.');

    $statement = mysqli_prepare($conn, 'SELECT p.id, m.media_path, m.media_type FROM posts p LEFT JOIN post_media m ON m.post_id = p.id WHERE p.user_id = ? AND p.title = ? LIMIT 1');
    mysqli_stmt_bind_param($statement, 'is', $userId, $validTitle);
    mysqli_stmt_execute($statement);
    $savedPost = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)) ?: [];
    mysqli_stmt_close($statement);
    $assert((int) ($savedPost['id'] ?? 0) > 0 && ($savedPost['media_type'] ?? '') === 'image',
        'Valid upload creates a post-media record classified as an image.');
    $savedPath = (string) ($savedPost['media_path'] ?? '');
    $assert(preg_match('~^uploads/posts/post-' . $userId . '-[a-f0-9]{24}\.png$~', $savedPath) === 1
        && is_file(__DIR__ . '/../' . $savedPath), 'Uploaded content is stored under a generated owner-scoped filename.');

    $statement = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM posts WHERE user_id = ? AND title IN (?, ?)');
    mysqli_stmt_bind_param($statement, 'iss', $userId, $spoofedTitle, $tooManyTitle);
    mysqli_stmt_execute($statement);
    $rejectedPostCount = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($statement))['total'];
    mysqli_stmt_close($statement);
    $assert($rejectedPostCount === 0, 'Rejected uploads do not create posts.');
} catch (Throwable $exception) {
    $failure = $exception->getMessage();
} finally {
    try {
        if ($conn instanceof mysqli) {
            if ($userId > 0) {
                $statement = mysqli_prepare($conn, 'SELECT media_path FROM post_media WHERE post_id IN (SELECT id FROM posts WHERE user_id = ?)');
                mysqli_stmt_bind_param($statement, 'i', $userId);
                mysqli_stmt_execute($statement);
                $result = mysqli_stmt_get_result($statement);
                while ($row = mysqli_fetch_assoc($result)) deletePostMedia((string) $row['media_path'], $userId);
                mysqli_stmt_close($statement);

                $statement = mysqli_prepare($conn, 'DELETE FROM users WHERE id = ? AND username = ? AND email = ?');
                mysqli_stmt_bind_param($statement, 'iss', $userId, $username, $email);
                mysqli_stmt_execute($statement);
                if (mysqli_stmt_affected_rows($statement) !== 1) throw new RuntimeException('Could not remove the disposable account.');
                mysqli_stmt_close($statement);
            }
            mysqli_close($conn);
        }
    } catch (Throwable $cleanupError) {
        $failure = ($failure ? $failure . '; ' : '') . 'Cleanup failed: ' . $cleanupError->getMessage();
    }
    foreach ($temporaryFiles as $path) if (is_file($path)) unlink($path);
    if (is_file($cookie)) unlink($cookie);
}

if ($failure !== null) {
    fwrite(STDERR, "Post media validation HTTP tests failed: {$failure}\n");
    exit(1);
}

echo "Post media validation HTTP tests passed ({$checks} checks).\n";
