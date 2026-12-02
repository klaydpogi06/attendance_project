<?php
/** Shared helpers for the absence excuse workflow. */
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

const ABSENCE_EXCUSE_MAX_UPLOAD_BYTES = 5242880;

function absence_excuse_status_badge(string $status): string
{
    return match ($status) {
        'pending' => 'absence-status-pending',
        'approved' => 'absence-status-approved',
        'rejected' => 'absence-status-rejected',
        default => 'absence-status-unknown',
    };
}

function absence_excuse_validate_upload(array $file): array
{
    if (!isset($file['error']) || is_array($file['error'])) {
        throw new InvalidArgumentException('Choose one supporting document to upload.');
    }
    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException(match ((int)$file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The document exceeds the 5 MB upload limit.',
            UPLOAD_ERR_NO_FILE => 'A supporting document is required.',
            default => 'The document could not be uploaded. Please try again.',
        });
    }
    if (!isset($file['tmp_name'], $file['size']) || !is_uploaded_file((string)$file['tmp_name'])) {
        throw new InvalidArgumentException('The uploaded document is invalid.');
    }
    if ((int)$file['size'] < 1 || (int)$file['size'] > ABSENCE_EXCUSE_MAX_UPLOAD_BYTES) {
        throw new InvalidArgumentException('Choose a document no larger than 5 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file((string)$file['tmp_name']);
    $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    if (!is_string($mime) || !isset($extensions[$mime])) {
        throw new InvalidArgumentException('Only PDF, JPEG, and PNG documents are accepted.');
    }

    $originalName = trim(basename(str_replace('\\', '/', (string)($file['name'] ?? 'document'))));
    $originalName = preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?: 'document';
    if (function_exists('mb_substr')) {
        $originalName = mb_substr($originalName, 0, 255, 'UTF-8');
    } else {
        $originalName = substr($originalName, 0, 255);
    }

    return ['mime' => $mime, 'extension' => $extensions[$mime], 'original_name' => $originalName];
}

function absence_excuse_storage_directory(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'absence_excuses';
}

function absence_excuse_store_upload(array $file, string $extension): string
{
    $directory = absence_excuse_storage_directory();
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('The document storage directory could not be created.');
    }
    $filename = bin2hex(random_bytes(24)) . '.' . $extension;
    if (!move_uploaded_file((string)$file['tmp_name'], $directory . DIRECTORY_SEPARATOR . $filename)) {
        throw new RuntimeException('The supporting document could not be saved.');
    }
    return $filename;
}

function absence_excuse_attachment_file(string $storedName): ?string
{
    if (!preg_match('/^[a-f0-9]{48}\.(pdf|jpg|png)$/', $storedName)) {
        return null;
    }
    $directory = realpath(absence_excuse_storage_directory());
    if ($directory === false) {
        return null;
    }
    $file = realpath($directory . DIRECTORY_SEPARATOR . $storedName);
    if ($file === false || !str_starts_with($file, $directory . DIRECTORY_SEPARATOR) || !is_file($file)) {
        return null;
    }
    return $file;
}
