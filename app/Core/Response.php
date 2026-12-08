<?php

declare(strict_types=1);

namespace App\Core;

/**
 * An HTTP response: status, headers and body (or a file to stream).
 */
final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private string $body = '',
        private int $status = 200,
        private array $headers = [],
        private ?string $filePath = null,
    ) {
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * @param array<mixed> $data
     */
    public static function json(array $data, int $status = 200): self
    {
        return new self(
            (string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $status,
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * Redirect to an application path (never to an external host).
     */
    public static function redirect(string $path, int $status = 303): self
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            $path = '/';
        }

        return new self('', $status, ['Location' => url($path)]);
    }

    /**
     * Stream a private file (e.g. a certificate PDF) to the client.
     */
    public static function file(string $path, string $downloadName, string $mime, bool $inline = false): self
    {
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) ?? 'download';
        $disposition = ($inline ? 'inline' : 'attachment') . '; filename="' . $safeName . '"';

        return new self('', 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
        ], $path);
    }

    /**
     * In-memory download (e.g. a generated PDF or CSV export).
     */
    public static function download(string $content, string $downloadName, string $mime): self
    {
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) ?? 'download';

        return new self($content, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        if ($this->filePath !== null) {
            return (string) file_get_contents($this->filePath);
        }

        return $this->body;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;

        return $clone;
    }

    /**
     * Emit status, headers and body to the client (production only).
     */
    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            // Always state the length, so the client sees the response as complete at once and
            // the headers never depend on what the request did (public/index.php, DeferredActions).
            $length = $this->filePath !== null ? @filesize($this->filePath) : strlen($this->body);
            if ($this->header('Content-Length') === null && $length !== false) {
                header('Content-Length: ' . $length);
            }
        }
        if ($this->filePath !== null) {
            readfile($this->filePath);

            return;
        }
        echo $this->body;
    }
}
