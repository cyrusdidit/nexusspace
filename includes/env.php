<?php

declare(strict_types=1);

// Set safe defaults before reading local configuration, which may itself fail.
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);
}

/**
 * Read request-local values loaded from config files before falling back to
 * the process environment. Avoid putenv(): under threaded Apache, changing
 * process environment variables per request can race with concurrent requests.
 */
function nexusspaceGetenv(string $name): string|false
{
    $values = $GLOBALS['nexusspace_environment'] ?? [];
    if (is_array($values) && array_key_exists($name, $values)) return $values[$name];
    foreach ([$_SERVER, $_ENV] as $source) {
        if (array_key_exists($name, $source) && is_string($source[$name])) return $source[$name];
    }
    return getenv($name);
}

function loadLocalEnvironment(string $path): void
{
    if (!is_file($path)) return;

    $values = parse_ini_file($path, false, INI_SCANNER_RAW);
    if (!is_array($values)) return;

    // Keep source-adjacent .env files for local development only. Hosted
    // deployments must inject secrets through the process or secret manager.
    $environment = nexusspaceGetenv('NEXUSSPACE_ENV');
    if ($environment === false) $environment = (string) ($values['NEXUSSPACE_ENV'] ?? '');
    if (!in_array(strtolower(trim((string) $environment)), ['development', 'dev', 'local'], true)) return;

    foreach ($values as $name => $value) {
        if (!is_string($name) || !is_string($value) || nexusspaceGetenv($name) !== false) continue;
        $GLOBALS['nexusspace_environment'][$name] = $value;
        $_ENV[$name] = $value;
    }
}

function loadExternalEnvironment(string $path): bool
{
    $resolvedPath = realpath($path);
    $sourceRoot = realpath(dirname(__DIR__));
    if ($resolvedPath === false || $sourceRoot === false) return false;

    $normalizedPath = strtolower(str_replace('\\', '/', $resolvedPath));
    $normalizedRoot = rtrim(strtolower(str_replace('\\', '/', $sourceRoot)), '/') . '/';
    if (str_starts_with($normalizedPath, $normalizedRoot)) return false;

    $values = parse_ini_file($resolvedPath, false, INI_SCANNER_RAW);
    if (!is_array($values)) return false;
    foreach ($values as $name => $value) {
        if (!is_string($name) || !is_string($value) || nexusspaceGetenv($name) !== false) continue;
        $GLOBALS['nexusspace_environment'][$name] = $value;
        $_ENV[$name] = $value;
    }
    return true;
}

$projectEnvironmentPath = dirname(__DIR__) . '/.env';
loadLocalEnvironment($projectEnvironmentPath);
$externalEnvironmentPath = nexusspaceGetenv('NEXUSSPACE_ENV_FILE');
if (is_string($externalEnvironmentPath) && trim($externalEnvironmentPath) !== '') {
    loadExternalEnvironment(trim($externalEnvironmentPath));
}

function nexusspaceIsDevelopment(): bool
{
    return in_array(strtolower(trim((string) (nexusspaceGetenv('NEXUSSPACE_ENV') ?: 'production'))), ['development', 'dev', 'local'], true);
}

function nexusspaceIsValidPublicUrl(string $url): bool
{
    if (filter_var($url, FILTER_VALIDATE_URL) === false) return false;
    $parts = parse_url($url);
    if (!is_array($parts)
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!nexusspaceIsDevelopment()) {
        $host = strtolower(rtrim((string) $parts['host'], '.'));
        if ($host === 'localhost' || preg_match('/\.(?:localhost|local|test|invalid|example)$/', $host)) return false;
        if (filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        return $scheme === 'https';
    }
    return in_array($scheme, ['http', 'https'], true);
}

function redactDiagnosticMessage(string $message): string
{
    $message = preg_replace('~(https?://)[^/@\s:]+(?::[^/@\s]*)?@~i', '$1[credentials-redacted]@', $message) ?? '[message redacted]';
    $message = preg_replace('~https?://[^\s<>"\']+\?[^\s<>"\']*~i', '[URL with query redacted]', $message) ?? '[message redacted]';
    $message = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=:-]+/i', '$1 [redacted]', $message) ?? '[message redacted]';
    $message = preg_replace(
        '/\b(authorization(?:[_ -]?code)?|auth[_ -]?code|oauth[_ -]?code|access[_-]?token|refresh[_-]?token|client[_-]?secret|clientsecret|api[_-]?key|apikey|app[_-]?key|steam[_-]?web[_-]?api[_-]?key|passwords?|passwd|code[_-]?(?:verifier|challenge)?|oauth[_-]?state|state|secret|token|key)\b(\s*[:=]\s*|\s+)(?:"[^"]*"|\'[^\']*\'|[^\s,;&]+)/i',
        '$1$2[redacted]',
        $message
    ) ?? '[message redacted]';

    return substr(str_replace(["\r", "\n", "\0"], ' ', $message), 0, 1000);
}

function logSafeDiagnostic(string $context, string $type, int|string $code, string $message): void
{
    $context = preg_replace('/[^A-Za-z0-9_. -]/', '?', $context) ?? 'application';
    error_log(json_encode([
        'application' => 'NexusSpace',
        'context' => substr($context, 0, 80),
        'exception' => preg_replace('/[^A-Za-z0-9_\\\\]/', '', $type) ?: 'Throwable',
        'code' => (string) $code,
        'message' => redactDiagnosticMessage($message),
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'NexusSpace error logging failed.');
}

function logSafeException(Throwable $exception, string $context): void
{
    logSafeDiagnostic($context, get_class($exception), (int) $exception->getCode(), $exception->getMessage());
}

function safeUserFacingError(Throwable $exception, string $fallback, string $context): string
{
    logSafeException($exception, $context);
    // Validation exceptions here are constructed by application code; unexpected
    // infrastructure failures keep the caller's safe fallback.
    return $exception instanceof InvalidArgumentException
        ? redactDiagnosticMessage($exception->getMessage())
        : $fallback;
}

function renderSafeServerError(): void
{
    if (headers_sent()) return;

    http_response_code(500);
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    $script = strtolower((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (str_contains($accept, 'application/json') || preg_match('~(?:activity|notifications|post-actions|post-updates|status-visibility|spotify|steam|friend-notifications).*\.php$~', $script)) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['error' => 'Something went wrong. Please try again later.']);
        return;
    }

    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Something went wrong</title><main><h1>Something went wrong</h1><p>Please try again later.</p></main></html>';
}

function configureApplicationErrorHandling(): void
{
    if (PHP_SAPI === 'cli') return;

    $development = nexusspaceIsDevelopment();

    ini_set('display_errors', $development ? '1' : '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);

    if ($development) return;

    // PHP's built-in logger writes raw warning text. Route reportable runtime
    // errors through the same redaction used for exception diagnostics.
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) return false;
        logSafeDiagnostic('PHP runtime at ' . $file . ':' . $line, 'PHP error', $severity, $message);
        return true;
    });

    set_exception_handler(static function (Throwable $exception): void {
        logSafeException($exception, 'Uncaught exception');
        renderSafeServerError();
    });
    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if (!is_array($error) || !in_array($error['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
        logSafeDiagnostic('Fatal PHP error', 'PHP fatal', (int) $error['type'], (string) ($error['message'] ?? 'Unknown fatal error'));
        renderSafeServerError();
    });
}

configureApplicationErrorHandling();
