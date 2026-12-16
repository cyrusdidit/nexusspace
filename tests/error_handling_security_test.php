<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/env.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
};

$sensitiveMessage = 'request failed: https://user:url-secret@provider.example/callback?code=oauth-secret&state=state-secret Authorization: Bearer access-secret password="password-secret" api_key=api-secret authorization code auth-code-secret';
$redacted = redactDiagnosticMessage($sensitiveMessage);
foreach (['url-secret', 'oauth-secret', 'state-secret', 'access-secret', 'password-secret', 'api-secret', 'auth-code-secret'] as $secret) {
    $assert(!str_contains($redacted, $secret), 'Diagnostic redaction removes ' . $secret . '.');
}
$assert(str_contains($redacted, '[URL with query redacted]'), 'OAuth callback query strings are removed from diagnostics.');
$assert(strlen(redactDiagnosticMessage(str_repeat('x', 1200))) <= 1000, 'Diagnostic messages are length limited.');
$assert(safeUserFacingError(new RuntimeException('database password=hunter2'), 'Please retry safely.', 'test') === 'Please retry safely.',
    'Unexpected exceptions return the caller’s safe message.');
$assert(safeUserFacingError(new InvalidArgumentException('Choose a supported image.'), 'Please retry safely.', 'test') === 'Choose a supported image.',
    'Application validation errors remain useful to users.');
$assert(!str_contains(safeUserFacingError(new InvalidArgumentException('Invalid token=private-token.'), 'Please retry safely.', 'test'), 'private-token'),
    'Validation messages are redacted before they are shown to users.');

ob_start();
renderSafeServerError();
$htmlFailure = ob_get_clean();
$assert(is_string($htmlFailure) && str_contains($htmlFailure, '<h1>Something went wrong</h1>')
    && !str_contains($htmlFailure, 'Stack trace'), 'HTML failures show a safe message without a stack trace.');
$_SERVER['HTTP_ACCEPT'] = 'application/json';
ob_start();
renderSafeServerError();
$jsonFailure = ob_get_clean();
$failurePayload = is_string($jsonFailure) ? json_decode($jsonFailure, true) : null;
$assert(($failurePayload['error'] ?? '') === 'Something went wrong. Please try again later.',
    'JSON failures return a safe generic error.');
unset($_SERVER['HTTP_ACCEPT']);

$logPath = tempnam(sys_get_temp_dir(), 'nexus-safe-error-log-');
if ($logPath === false) throw new RuntimeException('Could not create a temporary error log.');
$previousErrorLog = ini_get('error_log');
try {
    ini_set('error_log', $logPath);
    logSafeException(new RuntimeException('OAuth failed with access_token=private-token and code=private-code'), 'Regression test');
    $logged = file_get_contents($logPath);
    $assert(is_string($logged) && !str_contains($logged, 'private-token') && !str_contains($logged, 'private-code'),
        'Exception logs never contain access tokens or authorization codes.');
    $assert(is_string($logged) && str_contains($logged, 'RuntimeException') && str_contains($logged, 'OAuth failed'),
        'Exception logs retain useful, sanitized diagnostics.');
} finally {
    if (is_string($previousErrorLog)) ini_set('error_log', $previousErrorLog);
    if (is_file($logPath)) unlink($logPath);
}

echo "Error handling security tests passed ({$assertions} assertions).\n";
