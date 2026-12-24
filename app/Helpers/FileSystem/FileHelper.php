<?php

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Extensions that may ever be stored through the generic helpers (#6/#18).
 * Anything else (php, html, svg, exe, ...) is rejected here as a second
 * line of defence behind each endpoint's own validation.
 */
function allowedUploadExtensions(): array
{
    return ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'txt'];
}

function assertSafeUpload($file): string
{
    if (!$file || !$file->isValid()) {
        throw new \InvalidArgumentException('Invalid file upload');
    }
    $extension = strtolower((string) $file->getClientOriginalExtension());
    if (!in_array($extension, allowedUploadExtensions(), true)) {
        throw new \InvalidArgumentException('This file type is not allowed.');
    }
    return $extension;
}

/**
 * Upload to S3 under a random UUID name (original filename is never used,
 * so no overwrite / path characters / double extensions). Returns the
 * public URL when AWS_URL/AWS_FILE_LOAD_BASE is configured, otherwise the
 * storage path.
 */
function uploadFileToS3($file, $directory = 'uploads')
{
    $extension = assertSafeUpload($file);
    $directory = trim(str_replace('..', '', (string) $directory), '/');
    $fileName = Str::uuid() . '.' . $extension;

    try {
        $filePath = $file->storeAs($directory, $fileName, 's3');
    } catch (\Throwable $e) {
        Log::error('S3 file upload failed: ' . $e->getMessage());
        $filePath = false;
    }
    if ($filePath === false) {
        throw new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException(null, 'The file could not be saved right now. Please try again later.');
    }

    $base = config('filesystems.disks.s3.url') ?: config('filesystems.disks.s3.file_load_base');
    return $base ? rtrim($base, '/') . '/' . $filePath : $filePath;
}

/** Storage path of a stored file value, whether it is a path or a full URL. */
function storedFilePath(string $value): string
{
    $value = strtok($value, '?');
    foreach (['url', 'file_load_base'] as $key) {
        $base = rtrim((string) config("filesystems.disks.s3.$key"), '/');
        if ($base !== '' && str_starts_with($value, $base . '/')) {
            return substr($value, strlen($base) + 1);
        }
    }
    if (!filter_var($value, FILTER_VALIDATE_URL)) {
        return $value;
    }
    $path = ltrim(rawurldecode((string) parse_url($value, PHP_URL_PATH)), '/');
    $bucket = (string) config('filesystems.disks.s3.bucket');
    return $bucket !== '' && str_starts_with($path, $bucket . '/') ? substr($path, strlen($bucket) + 1) : $path;
}

/** Link for a personal document: signed for 30 minutes when documents are private. */
function documentUrl(?string $value): ?string
{
    if (!$value || !config('filesystems.disks.s3.private_documents')) {
        return $value;
    }
    $path = storedFilePath($value);
    if (!preg_match('#^(resumes|certificates|interest_files)/#', $path) || str_contains($path, '..')) {
        return $value;
    }
    try {
        return Storage::disk('s3')->temporaryUrl($path, now()->addMinutes(30));
    } catch (\Throwable $e) {
        Log::error('Could not sign document link: ' . $e->getMessage());
        return null;
    }
}

/** Value to store: a signed link sent back by a form becomes the plain path again. */
function documentForStorage($value)
{
    return is_string($value) && str_contains($value, 'X-Amz-Signature=') ? storedFilePath($value) : $value;
}

/** Upload to the private 'protected' disk under a random name. */
function uploadFileToProtected($file, $directory = 'uploads')
{
    $extension = assertSafeUpload($file);
    $directory = trim(str_replace('..', '', (string) $directory), '/');
    return $file->storeAs($directory, Str::uuid() . '.' . $extension, 'protected');
}
