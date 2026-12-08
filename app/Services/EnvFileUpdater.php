<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Rewrites secrets in config/env.php for bin/rotate-keys.php (FR12, POTVMS.md §5.15 key
 * rotation) without disturbing anything else in the file.
 *
 * Only the named entries are replaced, in place, as PHP string or list literals; comments,
 * layout, line endings and every other entry stay byte-for-byte the same. The result is
 * written to a temporary file next to the original (same permission bits, and the same owner
 * when running as root), read back and compared entry by entry with the original before
 * install() renames it over the original, so the switch is atomic and a half-written env.php
 * can't happen. Values are never printed.
 */
final class EnvFileUpdater
{
    /**
     * The array an env file returns.
     *
     * @return array<string, mixed>
     * @throws \RuntimeException when the file is missing or does not return an array
     */
    public static function read(string $path): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException('Env file not found: ' . $path);
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
        $values = (static fn (string $file): mixed => require $file)($path);
        if (!is_array($values)) {
            throw new \RuntimeException('Env file does not return an array: ' . $path);
        }

        return $values;
    }

    /**
     * Write a copy of the env file with the given entries replaced (or APP_PREVIOUS_KEYS
     * added after APP_KEY when it is missing) and check it. Nothing is changed at $path yet.
     *
     * @param array<string, string|list<string>> $changes entry => new value: a string, or a
     *                                                     list of strings (APP_PREVIOUS_KEYS)
     * @return string path of the checked temporary file, for install() or discard()
     * @throws \RuntimeException when an entry can't be located exactly once or the check fails
     */
    public function prepare(string $path, array $changes): string
    {
        $original = self::read($path);
        $source = (string) file_get_contents($path);
        $updated = $source;
        foreach ($changes as $name => $value) {
            $updated = is_array($value) ? self::replaceList($updated, $name, $value) : self::replaceString($updated, $name, $value);
        }

        $temp = dirname($path) . '/.' . basename($path) . '.rotate-' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temp, 'x');
        if ($handle === false) {
            throw new \RuntimeException('Could not create a temporary file next to ' . $path . ' (is the directory writable?).');
        }
        try {
            $mode = fileperms($path);
            @chmod($temp, $mode === false ? 0600 : $mode & 0777);
            if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0) {
                @chown($temp, (int) fileowner($path));
                @chgrp($temp, (int) filegroup($path));
            }
            if (fwrite($handle, $updated) !== strlen($updated) || !fflush($handle)) {
                throw new \RuntimeException('Could not write the new env file.');
            }
            fclose($handle);
            $handle = null;
            self::check($original, self::read($temp), $changes);
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            @unlink($temp);
            throw $e;
        }

        return $temp;
    }

    /**
     * Atomically replace the env file with a prepared copy.
     *
     * @throws \RuntimeException when the rename fails (the prepared file is left in place)
     */
    public function install(string $prepared, string $path): void
    {
        if (!is_file($prepared) || !@rename($prepared, $path)) {
            throw new \RuntimeException('Could not move ' . $prepared . ' over ' . $path . '.');
        }
        clearstatcache(true, $path);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }

    /**
     * Delete a prepared copy that will not be installed.
     */
    public function discard(string $prepared): void
    {
        if (is_file($prepared)) {
            @unlink($prepared);
        }
    }

    private static function replaceString(string $source, string $name, string $value): string
    {
        $pattern = '/(([\'"])' . preg_quote($name, '/') . '\2\s*=>\s*)(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/';
        self::assertSingle($source, $pattern, $name);

        return (string) preg_replace_callback($pattern, static fn (array $m): string => $m[1] . var_export($value, true), $source);
    }

    /**
     * @param list<string> $values
     */
    private static function replaceList(string $source, string $name, array $values): string
    {
        $literal = '[' . implode(', ', array_map(static fn (string $v): string => var_export($v, true), $values)) . ']';
        $pattern = '/(([\'"])' . preg_quote($name, '/') . '\2\s*=>\s*)(\[[^\[\]]*\]|array\s*\([^()]*\))/';
        if (preg_match('/[\'"]' . preg_quote($name, '/') . '[\'"]\s*=>/', $source) === 1) {
            self::assertSingle($source, $pattern, $name);

            return (string) preg_replace_callback($pattern, static fn (array $m): string => $m[1] . $literal, $source);
        }

        // Missing (an env.php from before key rotation existed): add it after APP_KEY.
        if (preg_match('/^([ \t]*)[\'"]APP_KEY[\'"]\s*=>[^\n]*\n/m', $source, $m, PREG_OFFSET_CAPTURE) !== 1) {
            throw new \RuntimeException('Could not find APP_KEY in the env file to add ' . $name . ' after it.');
        }
        $eol = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $at = $m[0][1] + strlen($m[0][0]);

        return substr($source, 0, $at) . $m[1][0] . var_export($name, true) . ' => ' . $literal . ',' . $eol . substr($source, $at);
    }

    private static function assertSingle(string $source, string $pattern, string $name): void
    {
        $count = preg_match_all($pattern, $source);
        if ($count !== 1) {
            throw new \RuntimeException('Could not safely locate ' . $name . ' in the env file (found ' . (int) $count
                . ' plain literal(s)); edit it by hand.');
        }
    }

    /**
     * The rewritten file must hold exactly the new values and every other entry unchanged.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<string, string|list<string>> $changes
     */
    private static function check(array $before, array $after, array $changes): void
    {
        foreach ($changes as $name => $value) {
            if (($after[$name] ?? null) !== $value) {
                throw new \RuntimeException('The rewritten env file does not hold the new ' . $name . '; nothing was changed.');
            }
        }
        $expected = array_diff_key($before, $changes);
        $actual = array_diff_key($after, $changes);
        if ($expected !== $actual) {
            throw new \RuntimeException('Rewriting the env file would change other entries; nothing was changed.');
        }
    }
}
