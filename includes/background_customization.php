<?php

declare(strict_types=1);

require_once __DIR__ . '/rate_limit.php';

const USER_BACKGROUND_REGIONS = ['messages', 'profile_cover', 'profile_posts', 'dashboard_feed', 'dashboard_header'];
const USER_BACKGROUND_IMAGE_FITS = ['cover', 'contain', 'tile'];
const USER_BACKGROUND_DEFAULT_IMAGE = 'assets/images/y2k-sky-water.png';
const USER_BACKGROUND_DEFAULTS = [
    'messages' => '#f6fcff',
    'profile_cover' => '#238bc5',
    'profile_posts' => '#dff2ff',
    'dashboard_feed' => '#dff2ff',
    'dashboard_header' => '#238bc5',
];

function defaultUserBackgroundSettings(): array
{
    $settings = [];
    foreach (USER_BACKGROUND_REGIONS as $region) {
        $settings[$region] = [
            'region' => $region,
            'background_type' => 'image',
            'color_value' => USER_BACKGROUND_DEFAULTS[$region],
            'image_path' => USER_BACKGROUND_DEFAULT_IMAGE,
            'image_fit' => 'cover',
            'image_blur' => 0,
            'image_position_x' => 50.0,
            'image_position_y' => 50.0,
            'image_zoom' => 1.0,
            'linked_region' => null,
        ];
    }
    return $settings;
}

function readUserBackgroundSettings(mysqli $conn, int $userId): array
{
    $settings = defaultUserBackgroundSettings();
    $statement = mysqli_prepare($conn, 'SELECT region, background_type, color_value, image_path, image_fit, image_blur, image_position_x, image_position_y, image_zoom, linked_region FROM user_backgrounds WHERE user_id = ?');
    mysqli_stmt_bind_param($statement, 'i', $userId);
    mysqli_stmt_execute($statement);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($statement), MYSQLI_ASSOC);
    mysqli_stmt_close($statement);

    foreach ($rows as $row) {
        $region = $row['region'];
        if (!in_array($region, USER_BACKGROUND_REGIONS, true)) continue;
        $backgroundType = in_array($row['background_type'], ['color', 'image', 'linked'], true) ? $row['background_type'] : 'color';
        $colorValue = preg_match('/^#[0-9a-f]{6}$/i', $row['color_value'] ?? '') ? strtolower($row['color_value']) : USER_BACKGROUND_DEFAULTS[$region];
        $imagePath = is_string($row['image_path']) && ($row['image_path'] === USER_BACKGROUND_DEFAULT_IMAGE || preg_match('~^uploads/backgrounds/[a-z0-9._-]+$~i', $row['image_path'])) ? $row['image_path'] : null;

        // Earlier installs stored the plain palette color as a row. Treat that
        // untouched value as the new default wallpaper without overwriting real
        // custom colors, uploaded images, or linked regions.
        if ($backgroundType === 'color' && $imagePath === null && $colorValue === USER_BACKGROUND_DEFAULTS[$region]) {
            $backgroundType = 'image';
            $imagePath = USER_BACKGROUND_DEFAULT_IMAGE;
        }
        $settings[$region] = [
            'region' => $region,
            'background_type' => $backgroundType,
            'color_value' => $colorValue,
            'image_path' => $imagePath,
            'image_fit' => in_array($row['image_fit'], USER_BACKGROUND_IMAGE_FITS, true) ? $row['image_fit'] : 'cover',
            'image_blur' => min(20, max(0, (int) $row['image_blur'])),
            'image_position_x' => min(100, max(0, (float) $row['image_position_x'])),
            'image_position_y' => min(100, max(0, (float) $row['image_position_y'])),
            'image_zoom' => min(3, max(1, (float) $row['image_zoom'])),
            'linked_region' => in_array($row['linked_region'], USER_BACKGROUND_REGIONS, true) ? $row['linked_region'] : null,
        ];
    }
    return $settings;
}

function saveUserBackgroundSetting(mysqli $conn, int $userId, string $region, string $type, ?string $color, ?string $imagePath, ?string $linkedRegion, string $imageFit = 'cover', int $imageBlur = 0, float $imagePositionX = 50, float $imagePositionY = 50, float $imageZoom = 1): void
{
    if (!in_array($region, USER_BACKGROUND_REGIONS, true)) throw new InvalidArgumentException('Unknown background region.');
    if (!in_array($type, ['color', 'image', 'linked'], true)) throw new InvalidArgumentException('Unknown background type.');
    if ($color !== null && !preg_match('/^#[0-9a-f]{6}$/i', $color)) throw new InvalidArgumentException('Invalid background color.');
    if ($imagePath !== null && $imagePath !== USER_BACKGROUND_DEFAULT_IMAGE && !preg_match('~^uploads/backgrounds/[a-z0-9._-]+$~i', $imagePath)) throw new InvalidArgumentException('Invalid background image path.');
    if ($type === 'color' && $color === null) throw new InvalidArgumentException('Invalid background color.');
    if ($type === 'image' && $imagePath === null) throw new InvalidArgumentException('Invalid background image path.');
    if (!in_array($imageFit, USER_BACKGROUND_IMAGE_FITS, true)) throw new InvalidArgumentException('Invalid background image fit.');
    if ($imageBlur < 0 || $imageBlur > 20) throw new InvalidArgumentException('Invalid background blur.');
    if ($imagePositionX < 0 || $imagePositionX > 100 || $imagePositionY < 0 || $imagePositionY > 100) throw new InvalidArgumentException('Invalid background position.');
    if ($imageZoom < 1 || $imageZoom > 3) throw new InvalidArgumentException('Invalid background zoom.');
    if ($type === 'linked' && (!in_array($linkedRegion, USER_BACKGROUND_REGIONS, true) || $linkedRegion === $region)) {
        throw new InvalidArgumentException('Invalid linked background region.');
    }

    $color = $color !== null ? strtolower($color) : null;
    $linkedRegion = $type === 'linked' ? $linkedRegion : null;
    $statement = mysqli_prepare($conn, 'INSERT INTO user_backgrounds (user_id, region, background_type, color_value, image_path, image_fit, image_blur, image_position_x, image_position_y, image_zoom, linked_region) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE background_type = VALUES(background_type), color_value = VALUES(color_value), image_path = VALUES(image_path), image_fit = VALUES(image_fit), image_blur = VALUES(image_blur), image_position_x = VALUES(image_position_x), image_position_y = VALUES(image_position_y), image_zoom = VALUES(image_zoom), linked_region = VALUES(linked_region)');
    mysqli_stmt_bind_param($statement, 'isssssiddds', $userId, $region, $type, $color, $imagePath, $imageFit, $imageBlur, $imagePositionX, $imagePositionY, $imageZoom, $linkedRegion);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
}

function storeUserBackgroundImage(mysqli $conn, array $upload, int $userId): string
{
    $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException(match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Use an image smaller than 5 MB.',
            UPLOAD_ERR_NO_FILE => 'Choose an image to upload.',
            default => 'The image upload failed. Please try again.',
        });
    }
    if (($upload['size'] ?? 0) > 5 * 1024 * 1024) throw new InvalidArgumentException('Use an image smaller than 5 MB.');
    $temporaryPath = is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : '';
    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) throw new InvalidArgumentException('The uploaded image could not be verified.');
    if (!consumeSecurityRateLimit($conn, 'background_upload_user', (string) $userId, 10, 3600)) {
        throw new SecurityRateLimitException('You have uploaded a lot of background images recently. Wait a while, then try again.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $dimensions = @getimagesize($temporaryPath);
    if (!isset($extensions[$mime]) || $dimensions === false) throw new InvalidArgumentException('Upload a JPG, PNG, WebP, or GIF image.');
    if ($dimensions[0] > 8000 || $dimensions[1] > 8000 || $dimensions[0] * $dimensions[1] > 40000000) {
        throw new InvalidArgumentException('Use an image under 40 megapixels and 8000 pixels per side.');
    }

    $uploadDirectory = __DIR__ . '/../uploads/backgrounds';
    if ((!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true)) || !is_writable($uploadDirectory)) {
        throw new RuntimeException('The background image could not be saved.');
    }
    $filename = 'background-' . $userId . '-' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($temporaryPath, $uploadDirectory . '/' . $filename)) {
        throw new RuntimeException('The background image could not be saved.');
    }
    return 'uploads/backgrounds/' . $filename;
}

function deleteUserBackgroundImage(?string $imagePath, int $userId): void
{
    $filename = basename($imagePath ?? '');
    if (!preg_match('/^background-' . preg_quote((string) $userId, '/') . '-[a-f0-9]{16}\.(?:jpg|png|webp|gif)$/', $filename)) return;
    $absolutePath = __DIR__ . '/../uploads/backgrounds/' . $filename;
    if (is_file($absolutePath)) @unlink($absolutePath);
}

function duplicateUserBackgroundImage(?string $imagePath, int $userId): ?string
{
    if ($imagePath === null) return null;
    if ($imagePath === USER_BACKGROUND_DEFAULT_IMAGE) return USER_BACKGROUND_DEFAULT_IMAGE;
    $filename = basename($imagePath);
    if (!preg_match('/^background-' . preg_quote((string) $userId, '/') . '-[a-f0-9]{16}\.(jpg|png|webp|gif)$/', $filename, $matches)) {
        throw new InvalidArgumentException('The source background image is invalid.');
    }

    $uploadDirectory = __DIR__ . '/../uploads/backgrounds';
    $sourcePath = $uploadDirectory . '/' . $filename;
    if (!is_file($sourcePath) || !is_readable($sourcePath)) {
        throw new RuntimeException('The source background image could not be read.');
    }

    $newFilename = 'background-' . $userId . '-' . bin2hex(random_bytes(8)) . '.' . $matches[1];
    if (!copy($sourcePath, $uploadDirectory . '/' . $newFilename)) {
        throw new RuntimeException('The background image could not be copied.');
    }
    return 'uploads/backgrounds/' . $newFilename;
}

function deleteUserBackgroundImageIfUnused(mysqli $conn, ?string $imagePath, int $userId): void
{
    if ($imagePath === null) return;
    $statement = mysqli_prepare($conn, 'SELECT COUNT(*) FROM user_backgrounds WHERE user_id = ? AND image_path = ?');
    mysqli_stmt_bind_param($statement, 'is', $userId, $imagePath);
    mysqli_stmt_execute($statement);
    $references = (int) mysqli_fetch_row(mysqli_stmt_get_result($statement))[0];
    mysqli_stmt_close($statement);
    if ($references === 0) deleteUserBackgroundImage($imagePath, $userId);
}

function resolveUserBackground(array $settings, string $region): array
{
    if (!in_array($region, USER_BACKGROUND_REGIONS, true)) throw new InvalidArgumentException('Unknown background region.');
    $visited = [];
    $currentRegion = $region;

    while (!isset($visited[$currentRegion])) {
        $visited[$currentRegion] = true;
        $setting = $settings[$currentRegion] ?? defaultUserBackgroundSettings()[$currentRegion];
        if ($setting['background_type'] !== 'linked' || !in_array($setting['linked_region'], USER_BACKGROUND_REGIONS, true)) {
            return $setting;
        }
        $currentRegion = $setting['linked_region'];
    }

    return defaultUserBackgroundSettings()[$region];
}
