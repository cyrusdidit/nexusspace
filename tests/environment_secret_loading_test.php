<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/env.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
};

$path = tempnam(sys_get_temp_dir(), 'nexus-env-');
if ($path === false) throw new RuntimeException('Could not create an environment fixture.');
$sourcePath = tempnam(__DIR__, 'nexus-source-env-');
if ($sourcePath === false) throw new RuntimeException('Could not create a source-tree environment fixture.');
$testKey = 'NEXUSSPACE_TEST_SECRET_LOADING';
$originalMode = getenv('NEXUSSPACE_ENV');
$originalValue = getenv($testKey);

try {
    file_put_contents($path, "NEXUSSPACE_ENV=development\n{$testKey}=fixture-secret\n");
    putenv('NEXUSSPACE_ENV=production');
    putenv($testKey);
    loadLocalEnvironment($path);
    $assert(getenv($testKey) === false, 'A production process never imports secrets from a source-adjacent .env file.');

    file_put_contents($path, "{$testKey}=external-secret\n");
    $assert(loadExternalEnvironment($path), 'An explicitly configured external environment file is accepted.');
    $assert(getenv($testKey) === 'external-secret', 'External secret files can supply production configuration.');

    file_put_contents($sourcePath, "{$testKey}=source-secret\n");
    putenv($testKey);
    $assert(!loadExternalEnvironment($sourcePath), 'External secret configuration rejects files under the source tree.');
    $assert(getenv($testKey) === false, 'Source-tree files cannot supply production secrets.');

    putenv('NEXUSSPACE_ENV=development');
    putenv($testKey);
    file_put_contents($path, "NEXUSSPACE_ENV=development\n{$testKey}=fixture-secret\n");
    loadLocalEnvironment($path);
    $assert(getenv($testKey) === 'fixture-secret', 'Local development can load its ignored .env file.');
} finally {
    if ($originalMode === false) putenv('NEXUSSPACE_ENV');
    else putenv('NEXUSSPACE_ENV=' . $originalMode);
    if ($originalValue === false) putenv($testKey);
    else putenv($testKey . '=' . $originalValue);
    if (is_file($path)) unlink($path);
    if (is_file($sourcePath)) unlink($sourcePath);
}

echo "Environment secret loading tests passed ({$assertions} assertions).\n";
