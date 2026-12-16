<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/spotify.php';
require_once __DIR__ . '/../includes/steam.php';
require_once __DIR__ . '/../includes/session.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
};

putenv('NEXUSSPACE_ENV=production');
$_SERVER['HTTPS'] = 'off';
unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
putenv('NEXUSSPACE_FORCE_SECURE_COOKIE=0');
$assert(nexusspaceSessionCookieIsSecure(), 'Production requires Secure cookies over an internal HTTP connection.');
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
$assert(nexusspaceSessionCookieIsSecure(), 'A trusted TLS proxy does not require trusting forwarded headers to secure cookies.');
putenv('NEXUSSPACE_ENV=development');
$_SERVER['HTTPS'] = 'off';
putenv('NEXUSSPACE_FORCE_SECURE_COOKIE=0');
$assert(!nexusspaceSessionCookieIsSecure(), 'Local HTTP development can use a non-Secure cookie.');
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
$assert(!nexusspaceSessionCookieIsSecure(), 'Untrusted forwarded headers do not enable Secure-cookie mode in development.');
$_SERVER['HTTPS'] = 'on';
$assert(nexusspaceSessionCookieIsSecure(), 'HTTPS development sets Secure cookies.');

putenv('NEXUSSPACE_ENV=production');
$assert(nexusspaceIsValidPublicUrl('https://social.example.com/nexusspace'), 'Production accepts a public HTTPS app URL.');
$assert(!nexusspaceIsValidPublicUrl('http://social.example.com/nexusspace'), 'Production rejects an HTTP app URL.');
$assert(!nexusspaceIsValidPublicUrl('https://localhost/nexusspace'), 'Production rejects localhost callback URLs.');
$assert(!nexusspaceIsValidPublicUrl('https://127.0.0.1/nexusspace'), 'Production rejects private IP callback URLs.');
$assert(!nexusspaceIsValidPublicUrl('https://user:password@social.example.com/nexusspace'), 'Public URLs cannot embed credentials.');

putenv('SPOTIFY_CLIENT_ID=test-client');
putenv('NEXUSSPACE_APP_KEY=' . str_repeat('a', 32));
putenv('NEXUSSPACE_URL=https://social.example.com/nexusspace');
putenv('SPOTIFY_REDIRECT_URI=https://social.example.com/nexusspace/pages/spotify-callback.php');
$assert(spotifyIsConfigured(), 'Spotify can be configured with HTTPS production URLs.');
putenv('SPOTIFY_REDIRECT_URI=http://social.example.com/nexusspace/pages/spotify-callback.php');
$assert(!spotifyIsConfigured(), 'Spotify is disabled for an HTTP production callback.');

putenv('STEAM_WEB_API_KEY=test-steam-key');
$assert(steamIsConfigured(), 'Steam can be configured with an HTTPS production app URL.');
putenv('NEXUSSPACE_URL=http://social.example.com/nexusspace');
$assert(!steamIsConfigured(), 'Steam is disabled for an HTTP production app URL.');

putenv('NEXUSSPACE_ENV=development');
$assert(nexusspaceIsValidPublicUrl('http://localhost/nexusspace'), 'Local development accepts localhost HTTP URLs.');

echo "Production HTTPS configuration tests passed ({$assertions} assertions).\n";
