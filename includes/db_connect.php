<?php

declare(strict_types=1);

require_once __DIR__ . '/env.php';

$dbHost = getenv('DB_HOST');
$dbPortValue = getenv('DB_PORT');
$dbName = getenv('DB_NAME');
$dbUser = getenv('DB_USER');
$dbPassword = getenv('DB_PASSWORD');
$dbPort = is_string($dbPortValue) && ctype_digit($dbPortValue) ? (int) $dbPortValue : 3306;

if (!is_string($dbHost) || $dbHost === '' || !is_string($dbName) || $dbName === '' || !is_string($dbUser) || $dbUser === '' || $dbPassword === false || $dbPort < 1 || $dbPort > 65535) {
    error_log('NexusSpace database configuration is incomplete.');
    http_response_code(500);
    exit('The application is temporarily unavailable.');
}

try {
    $conn = mysqli_connect($dbHost, $dbUser, $dbPassword, $dbName, $dbPort);
} catch (mysqli_sql_exception $exception) {
    error_log('NexusSpace database connection failed with ' . get_class($exception) . ' (code ' . (int) $exception->getCode() . ').');
    $conn = false;
}

if (!$conn) {
    http_response_code(500);
    exit('The application is temporarily unavailable.');
}

mysqli_set_charset($conn, 'utf8mb4');

function logSafeException(Throwable $exception, string $context): void
{
    $exceptionType = get_class($exception);
    $exceptionCode = (int) $exception->getCode();
    error_log('NexusSpace ' . $context . ' failed with ' . $exceptionType . ' (code ' . $exceptionCode . ').');
}

function safeUserFacingError(Throwable $exception, string $fallback, string $context): string
{
    logSafeException($exception, $context);
    // These application validation errors are deliberately written for users;
    // infrastructure and unexpected failures keep the caller's safe fallback.
    if ($exception instanceof InvalidArgumentException) return $exception->getMessage();
    return $fallback;
}
