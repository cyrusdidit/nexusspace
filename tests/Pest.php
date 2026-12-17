<?php

use Tests\TestCase;

// On Windows, Symfony Process closes the Playwright server's stdin pipe as soon
// as the shell wrapper starts. Playwright treats that as a shutdown request.
// Keep stdin close from stopping only Pest's run-server child process.
$pestPlaywrightServerShim = realpath(__DIR__ . '/support/playwright-server-keepalive.cjs');
if (PHP_OS_FAMILY === 'Windows' && is_string($pestPlaywrightServerShim)) {
    $currentNodeOptions = getenv('NODE_OPTIONS');
    // Node's NODE_OPTIONS parser treats backslashes as escapes even inside
    // quotes, so pass the absolute preload path with forward slashes.
    $shimPath = str_replace('\\', '/', $pestPlaywrightServerShim);
    $shimOption = '--require=' . $shimPath;
    if (!is_string($currentNodeOptions) || !str_contains($currentNodeOptions, $pestPlaywrightServerShim)) {
        $nextNodeOptions = trim((is_string($currentNodeOptions) ? $currentNodeOptions . ' ' : '') . $shimOption);
        putenv('NODE_OPTIONS=' . $nextNodeOptions);
        $_ENV['NODE_OPTIONS'] = $nextNodeOptions;
        $_SERVER['NODE_OPTIONS'] = $nextNodeOptions;
    }
}

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/** Return the app's configured test database without exposing credentials. */
function nexusBrowserTestDatabase(): mysqli
{
    static $connection = null;
    if ($connection instanceof mysqli) return $connection;

    require __DIR__ . '/../includes/db_connect.php';
    if (!$conn instanceof mysqli) throw new RuntimeException('The NexusSpace test database is unavailable.');

    return $connection = $conn;
}

function nexusBrowserTestBaseUrl(): string
{
    $baseUrl = getenv('NEXUSSPACE_TEST_BASE_URL');
    if (!is_string($baseUrl) || trim($baseUrl) === '') $baseUrl = 'http://localhost';

    return rtrim($baseUrl, '/');
}

function nexusBrowserTestUrl(string $path): string
{
    return nexusBrowserTestBaseUrl() . '/' . ltrim($path, '/');
}

function nexusQueueBrowserTestIdentity(string $username, string $email): void
{
    $GLOBALS['nexus_browser_test_identities'][] = [$username, $email];
}

function nexusCreateBrowserTestUser(string $role): array
{
    $username = 'pest' . gmdate('ymdHis') . bin2hex(random_bytes(5)) . preg_replace('/[^a-z0-9]/i', '', $role);
    $email = $username . '@example.invalid';
    $password = 'NexusSpace!4862';
    nexusQueueBrowserTestIdentity($username, $email);

    $connection = nexusBrowserTestDatabase();
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $statement = mysqli_prepare($connection, 'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)');
    mysqli_stmt_bind_param($statement, 'sss', $username, $email, $passwordHash);
    mysqli_stmt_execute($statement);
    $userId = (int) mysqli_insert_id($connection);
    mysqli_stmt_close($statement);

    $verifyStatement = mysqli_prepare($connection, 'SELECT password_hash FROM users WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($verifyStatement, 'i', $userId);
    mysqli_stmt_execute($verifyStatement);
    $storedHash = mysqli_fetch_assoc(mysqli_stmt_get_result($verifyStatement))['password_hash'] ?? '';
    mysqli_stmt_close($verifyStatement);
    if (!password_verify($password, $storedHash)) throw new RuntimeException('The browser fixture password hash did not persist correctly.');

    return ['id' => $userId, 'username' => $username, 'email' => $email, 'password' => $password];
}

$GLOBALS['nexus_browser_test_identities'] = [];

afterEach(function (): void {
    $identities = $GLOBALS['nexus_browser_test_identities'] ?? [];
    if (!$identities) return;

    $connection = nexusBrowserTestDatabase();
    $statement = mysqli_prepare($connection, 'DELETE FROM users WHERE username = ? AND email = ?');
    foreach ($identities as [$username, $email]) {
        mysqli_stmt_bind_param($statement, 'ss', $username, $email);
        mysqli_stmt_execute($statement);
    }
    mysqli_stmt_close($statement);
    $GLOBALS['nexus_browser_test_identities'] = [];
});
