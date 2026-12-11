<?php
declare(strict_types=1);

/**
 * Thrown when an uploaded image is missing, too large, or not a real image.
 * The message is safe to show to the user.
 */
final class ImageUploadException extends RuntimeException
{
}

/**
 * Safely stores an uploaded image (shared by delivery proofs and menu photos).
 *
 * - Trusts nothing from the browser: the real type is read with finfo and
 *   confirmed with getimagesize(), and only JPG, PNG and WebP are accepted.
 * - The file name is random (48 hex chars), so user input never reaches the path.
 *
 * @param array<string,mixed> $upload  One entry from $_FILES.
 * @return string The stored file name, e.g. "3fa9...e1.jpg".
 * @throws ImageUploadException
 */
function store_uploaded_image(array $upload, string $directory, int $maxBytes = 5 * 1024 * 1024, string $label = 'Photo', int $directoryMode = 0755): string
{
    $error = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new ImageUploadException($label . ' must be smaller than ' . (int)round($maxBytes / 1048576) . ' MB.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)($upload['tmp_name'] ?? ''))) {
        throw new ImageUploadException($label . ' could not be uploaded. Please try again.');
    }
    $size = (int)($upload['size'] ?? 0);
    if ($size < 1 || $size > $maxBytes) {
        throw new ImageUploadException($label . ' must be smaller than ' . (int)round($maxBytes / 1048576) . ' MB.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        throw new ImageUploadException('Upload a JPG, PNG, or WebP image.');
    }
    $dimensions = @getimagesize($upload['tmp_name']);
    if ($dimensions === false || $dimensions[0] < 1 || $dimensions[1] < 1) {
        throw new ImageUploadException('That file is not a readable image.');
    }

    if (!is_dir($directory) && !mkdir($directory, $directoryMode, true) && !is_dir($directory)) {
        throw new RuntimeException('Image storage directory is unavailable: ' . $directory);
    }
    $filename = bin2hex(random_bytes(24)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($upload['tmp_name'], $directory . DIRECTORY_SEPARATOR . $filename)) {
        throw new RuntimeException('Could not move uploaded image into ' . $directory);
    }
    return $filename;
}

/** Public URL prefix and folder for uploaded menu photos. */
const MENU_IMAGE_URL_PREFIX = '/uploads/menu/';

function menu_image_directory(): string
{
    return dirname(__DIR__, 2) . '/public/uploads/menu';
}

/** True when $url points to a photo uploaded through the admin menu page. */
function is_uploaded_menu_image(?string $url): bool
{
    return is_string($url) && preg_match('#^/uploads/menu/[a-f0-9]{48}\.(?:jpg|png|webp)$#', $url) === 1;
}

/** Deletes an uploaded menu photo (no-op for HTTPS links and seed images). */
function delete_uploaded_menu_image(?string $url): void
{
    if (!is_uploaded_menu_image($url)) {
        return;
    }
    $path = menu_image_directory() . '/' . basename((string)$url);
    if (is_file($path)) {
        @unlink($path);
    }
}
