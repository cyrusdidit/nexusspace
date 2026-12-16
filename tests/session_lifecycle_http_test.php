<?php

declare(strict_types=1);

// End-to-end local test for session idle/absolute expiry and logout invalidation.
// Uses a temporary PHP server/session directory and a synthetic, nonexistent user ID.
if (!extension_loaded('curl')) throw new RuntimeException('The cURL extension is required.');

$appRoot = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nexus-session-test-' . bin2hex(random_bytes(6));
mkdir($tempRoot, 0700, true);
$router = $tempRoot . DIRECTORY_SEPARATOR . 'router.php';
$routerCode = <<<'ROUTER'
<?php
putenv('NEXUSSPACE_ENV=development');
ini_set('session.save_path', __DIR__);
define('NEXUSSPACE_SESSION_TEST_APP', APP_ROOT_VALUE);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/production-cookie') {
    putenv('NEXUSSPACE_ENV=production');
    $_SERVER['HTTPS'] = 'off';
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    require NEXUSSPACE_SESSION_TEST_APP . '/includes/session.php';
    session_write_close();
    echo 'cookie-issued';
    return true;
}
if ($path === '/seed') {
    require NEXUSSPACE_SESSION_TEST_APP . '/includes/session.php';
    $now = time();
    $kind = $_GET['kind'] ?? 'logout';
    $_SESSION['user_id'] = 4294967295;
    $_SESSION['security_csrf'] = 'session-lifecycle-test-token';
    $_SESSION['authenticated_at'] = $kind === 'absolute' ? $now - 43200 : $now - 60;
    $_SESSION['authenticated_last_active_at'] = $kind === 'idle' ? $now - 1800 : $now;
    session_write_close();
    echo 'seeded';
    return true;
}
if ($path === '/protected') {
    require NEXUSSPACE_SESSION_TEST_APP . '/includes/session.php';
    if (isset($_SESSION['user_id'])) {
        http_response_code(200);
        echo 'authenticated';
    } else {
        http_response_code(401);
        echo !empty($_SESSION['auth_expired']) ? 'expired' : 'anonymous';
    }
    return true;
}
if ($path === '/logout') {
    require NEXUSSPACE_SESSION_TEST_APP . '/logout.php';
    return true;
}
http_response_code(404);
return false;
ROUTER;
$routerCode = str_replace('APP_ROOT_VALUE', var_export($appRoot, true), $routerCode);
file_put_contents($router, $routerCode);

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) throw new RuntimeException('Could not reserve a local test port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr($address, ':'), 1);
$command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router];
$server = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $tempRoot . '/server.log', 'a'], 2 => ['file', $tempRoot . '/server.log', 'a']], $pipes, $tempRoot);
if (!is_resource($server)) throw new RuntimeException('Could not start the local PHP test server.');

$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};
$base = 'http://127.0.0.1:' . $port;
$request = static function (string $path, string $jar, ?array $post = null) use ($base): array {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 8,
        CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false]);
    if ($post !== null) curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $response = curl_exec($curl);
    if ($response === false) throw new RuntimeException('Local session test request failed.');
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return [$status, $response];
};

try {
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
        if ($probe !== false) { fclose($probe); $ready = true; break; }
        usleep(100000);
    }
    $assert($ready, 'Temporary PHP server did not start.');

    $productionJar = $tempRoot . DIRECTORY_SEPARATOR . 'production.cookies';
    [$status, $response] = $request('/production-cookie', $productionJar);
    $assert($status === 200 && preg_match('/^Set-Cookie: NEXUSSPACESESSID=[^\r\n]*;[^\r\n]*\bsecure\b/im', $response) === 1,
        'Production did not issue a Secure session cookie behind a TLS-terminating proxy.');

    foreach (['idle', 'absolute'] as $expiryKind) {
        $jar = $tempRoot . DIRECTORY_SEPARATOR . $expiryKind . '.cookies';
        $assert($request('/seed?kind=' . $expiryKind, $jar)[0] === 200, 'Could not seed the ' . $expiryKind . ' session.');
        [$status, $response] = $request('/protected', $jar);
        $assert($status === 401 && str_contains($response, 'expired'), ucfirst($expiryKind) . ' expiry did not invalidate the authenticated session.');
    }

    $jar = $tempRoot . DIRECTORY_SEPARATOR . 'logout.cookies';
    $assert($request('/seed?kind=logout', $jar)[0] === 200, 'Could not seed the logout session.');
    [$status] = $request('/logout', $jar, ['csrf_token' => 'session-lifecycle-test-token']);
    $assert($status === 302, 'Logout did not complete successfully.');
    [$status, $response] = $request('/protected', $jar);
    $assert($status === 401 && str_contains($response, 'anonymous'), 'The logged-out session remained authenticated on replay.');

    echo "Session lifecycle HTTP tests passed ({$checks} checks).\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (glob($tempRoot . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($tempRoot);
}
