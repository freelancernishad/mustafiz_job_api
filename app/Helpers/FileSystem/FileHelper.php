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

    $filePath = $file->storeAs($directory, $fileName, 's3');
    if ($filePath === false) {
        Log::error('S3 file upload failed');
        throw new \RuntimeException('Failed to upload file to S3');
    }

    $base = config('filesystems.disks.s3.url') ?: config('filesystems.disks.s3.file_load_base');
    return $base ? rtrim($base, '/') . '/' . $filePath : $filePath;
}

/** Upload to the private 'protected' disk under a random name. */
function uploadFileToProtected($file, $directory = 'uploads')
{
    $extension = assertSafeUpload($file);
    $directory = trim(str_replace('..', '', (string) $directory), '/');
    return $file->storeAs($directory, Str::uuid() . '.' . $extension, 'protected');
}
