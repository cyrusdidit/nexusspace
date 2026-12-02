<?php

declare(strict_types=1);

function safeLocalAvatarPath(?string $value, string $prefix = ''): string
{
    $path = trim($value ?? '');
    if ($path === ''
        || str_contains($path, '\\')
        || preg_match('/[\x00-\x1F\x7F]/', $path)
        || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $path)) {
        return '';
    }

    return str_starts_with($path, '/') ? $path : $prefix . $path;
}
