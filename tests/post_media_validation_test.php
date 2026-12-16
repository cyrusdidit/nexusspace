<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/post_media.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
};

$assert(postMediaUploadCount(['error' => UPLOAD_ERR_NO_FILE]) === 0, 'No-file upload is not counted.');
$assert(postMediaUploadCount(['name' => ['a.png', 'b.png'], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE]]) === 1,
    'Only submitted files count toward the batch limit.');
$assert(storePostMedia(['error' => UPLOAD_ERR_NO_FILE], 12) === null, 'Optional empty upload returns no media.');

$batch = [
    'name' => array_fill(0, POST_MEDIA_MAX_FILES + 1, 'fixture.txt'),
    'type' => array_fill(0, POST_MEDIA_MAX_FILES + 1, 'text/plain'),
    'tmp_name' => array_fill(0, POST_MEDIA_MAX_FILES + 1, ''),
    'error' => array_fill(0, POST_MEDIA_MAX_FILES + 1, UPLOAD_ERR_OK),
    'size' => array_fill(0, POST_MEDIA_MAX_FILES + 1, 1),
];
$rejectedBatch = false;
try {
    storePostMediaBatch($batch, 12);
} catch (InvalidArgumentException $exception) {
    $rejectedBatch = str_contains($exception->getMessage(), 'up to five');
}
$assert($rejectedBatch, 'Batch over the five-file limit fails before inspecting or moving files.');

$rejectedOversize = false;
try {
    storePostMedia(['error' => UPLOAD_ERR_INI_SIZE, 'tmp_name' => 'untrusted'], 12);
} catch (InvalidArgumentException $exception) {
    $rejectedOversize = str_contains($exception->getMessage(), 'larger than the server allows');
}
$assert($rejectedOversize, 'PHP upload-size errors are rejected before file processing.');

$temporaryPath = tempnam(sys_get_temp_dir(), 'nexus-upload-not-http-');
if ($temporaryPath === false || file_put_contents($temporaryPath, 'not an actual HTTP upload') === false) {
    throw new RuntimeException('Could not create an upload verification fixture.');
}
try {
    $rejectedLocalFile = false;
    try {
        storePostMedia([
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => $temporaryPath,
            'size' => filesize($temporaryPath),
        ], 12);
    } catch (InvalidArgumentException $exception) {
        $rejectedLocalFile = str_contains($exception->getMessage(), 'could not be verified');
    }
    $assert($rejectedLocalFile, 'A local path cannot masquerade as an HTTP-uploaded temporary file.');
} finally {
    if (is_file($temporaryPath)) unlink($temporaryPath);
}

echo "Post media validation unit tests passed ({$assertions} assertions).\n";
