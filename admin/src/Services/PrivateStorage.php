<?php

declare(strict_types=1);

namespace App\Services;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

/**
 * Private file storage outside the web root for guest ID proofs and payment proofs.
 */
class PrivateStorage
{
    public const MAX_FILE_BYTES = 5242880; // 5 MB

    public const ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

    private const ALLOWED_MIMES_BY_EXTENSION = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
    ];

    private string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        $this->baseDir = rtrim($baseDir ?? (__DIR__ . '/../../storage/private/bookings'), '/');
    }

    public function getBaseDir(): string
    {
        return $this->baseDir;
    }

    /**
     * Detect requests silently truncated by PHP when Content-Length exceeds post_max_size.
     */
    public function detectOversizedPost(ServerRequestInterface $request): ?string
    {
        $uploadedFiles = $request->getUploadedFiles();
        $postMax = $this->iniBytes('post_max_size');
        $contentLength = (int) $request->getHeaderLine('Content-Length');

        if (empty($uploadedFiles) && $postMax > 0 && $contentLength > $postMax) {
            return sprintf(
                'Upload too large: the request is %s but this server accepts at most %s per upload.',
                $this->formatBytes($contentLength),
                $this->formatBytes($postMax)
            );
        }

        return null;
    }

    /**
     * Validate and move an uploaded file into private storage using a random filename.
     *
     * @return array{relative_path: string, mime_type: string, size: int, extension: string}
     */
    public function storeUploadedFile(UploadedFileInterface $file, string $subDirectory = 'documents'): array
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException($this->describeUploadError($file->getError()), 400);
        }

        $size = (int) ($file->getSize() ?? 0);
        if ($size <= 0) {
            throw new RuntimeException('Uploaded file is empty.', 400);
        }

        if ($size > self::MAX_FILE_BYTES) {
            throw new RuntimeException(
                sprintf('File exceeds maximum allowed size of %s.', $this->formatBytes(self::MAX_FILE_BYTES)),
                413
            );
        }

        $extension = strtolower(pathinfo((string) ($file->getClientFilename() ?? ''), PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new RuntimeException('Only PDF, JPG, and PNG files are allowed.', 400);
        }

        $cleanSubDir = preg_replace('/[^a-z0-9_-]/i', '', $subDirectory) ?: 'documents';
        $targetDir = $this->baseDir . '/' . $cleanSubDir;
        if (!is_dir($targetDir) && !mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Unable to prepare private storage directory.', 500);
        }

        $filename = sprintf('%s_%s.%s', date('YmdHis'), bin2hex(random_bytes(16)), $extension);
        $relativePath = $cleanSubDir . '/' . $filename;
        $absolutePath = $targetDir . '/' . $filename;

        $file->moveTo($absolutePath);

        $detectedMime = $this->detectMimeType($absolutePath);
        if (!$this->isMimeAllowedForExtension($detectedMime, $extension)) {
            @unlink($absolutePath);
            throw new RuntimeException('File content does not match an allowed PDF, JPG, or PNG file.', 400);
        }

        return [
            'relative_path' => $relativePath,
            'mime_type' => $detectedMime,
            'size' => $size,
            'extension' => $extension,
        ];
    }

    /**
     * Resolve a stored relative path safely inside the private storage base directory.
     */
    public function resolvePath(string $relativePath): ?string
    {
        $baseReal = realpath($this->baseDir);
        if ($baseReal === false) {
            return null;
        }

        $cleanRelative = ltrim($relativePath, '/');
        if ($cleanRelative === '' || str_contains($cleanRelative, '..') || str_contains($cleanRelative, '\\')) {
            return null;
        }

        $candidate = realpath($baseReal . DIRECTORY_SEPARATOR . $cleanRelative);
        if ($candidate === false || !is_file($candidate)) {
            return null;
        }

        if (!str_starts_with($candidate, $baseReal . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $candidate;
    }

    /**
     * Delete a privately stored file if it exists inside the private storage directory.
     */
    public function delete(string $relativePath): bool
    {
        $resolved = $this->resolvePath($relativePath);
        if ($resolved === null) {
            return false;
        }

        return @unlink($resolved);
    }

    public function detectMimeType(string $absolutePath): string
    {
        if (!function_exists('finfo_open')) {
            throw new RuntimeException('The fileinfo extension is required to verify uploaded files.', 500);
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            throw new RuntimeException('Failed to initialize fileinfo MIME detector.', 500);
        }

        $mime = finfo_file($finfo, $absolutePath);

        return is_string($mime) ? $mime : '';
    }

    public function isMimeAllowedForExtension(string $mime, string $extension): bool
    {
        $allowed = self::ALLOWED_MIMES_BY_EXTENSION[strtolower($extension)] ?? [];

        return in_array($mime, $allowed, true);
    }

    public function describeUploadError(int $error): string
    {
        $limit = $this->formatBytes($this->iniBytes('upload_max_filesize'));

        return match ($error) {
            UPLOAD_ERR_INI_SIZE => "File is too large. This server accepts files up to {$limit}.",
            UPLOAD_ERR_FORM_SIZE => 'File is larger than the limit set by the upload form.',
            UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded. Please try again.',
            UPLOAD_ERR_NO_FILE => 'No file was selected.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server is missing its temporary upload folder. Contact the administrator.',
            UPLOAD_ERR_CANT_WRITE => 'Server could not write the file to disk. Contact the administrator.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension blocked the upload. Contact the administrator.',
            default => "File upload failed (error code {$error}).",
        };
    }

    public function iniBytes(string $key): int
    {
        $value = trim((string) ini_get($key));
        if ($value === '') {
            return 0;
        }

        $unit = strtolower($value[strlen($value) - 1]);
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => (int) $value,
        };
    }

    public function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];

        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, $i === 0 ? 0 : 1) . ' ' . $units[$i];
    }
}
