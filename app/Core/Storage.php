<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Private file storage under storage/ (above the web root). Files are only ever served
 * through a controller that has checked permission first.
 */
final class Storage
{
    public function __construct(private readonly string $root)
    {
    }

    /**
     * Absolute path for a relative storage path such as "certificates/2026/abc.pdf".
     */
    public function path(string $relative): string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if ($relative === '' || str_contains($relative, '..') || !preg_match('#^[A-Za-z0-9_\-./]+$#', $relative)) {
            throw new \InvalidArgumentException('Invalid storage path.');
        }

        return $this->root . '/' . $relative;
    }

    /**
     * Write contents to a relative path, creating directories as needed.
     */
    public function put(string $relative, string $contents): void
    {
        $path = $this->path($relative);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        if (file_put_contents($path, $contents, LOCK_EX) === false) {
            throw new \RuntimeException('Could not write to storage.');
        }
    }

    /**
     * Move an uploaded temp file into storage.
     */
    public function moveUpload(string $tmpPath, string $relative): void
    {
        $path = $this->path($relative);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $moved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $path) : rename($tmpPath, $path);
        if (!$moved) {
            throw new \RuntimeException('Could not store the uploaded file.');
        }
    }

    public function exists(string $relative): bool
    {
        return is_file($this->path($relative));
    }

    public function get(string $relative): string
    {
        $contents = file_get_contents($this->path($relative));
        if ($contents === false) {
            throw new \RuntimeException('Could not read from storage.');
        }

        return $contents;
    }

    public function delete(string $relative): void
    {
        $path = $this->path($relative);
        if (is_file($path)) {
            unlink($path);
        }
    }
}
