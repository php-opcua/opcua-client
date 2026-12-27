<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Cache;

use JsonException;
use Psr\SimpleCache\CacheInterface;

/**
 * File-based PSR-16 cache. Each entry is stored as JSON `{"v": <value>, "e": <expiresAt|null>}`.
 * Entries written by pre-4.3.0 versions use `serialize()` and are discarded on first access.
 */
class FileCache implements CacheInterface
{
    use SimpleCacheTrait;

    private string $directory;

    /**
     * @param string $directory Path to the cache directory. Created if it does not exist.
     * @param int $defaultTtl Default time-to-live in seconds. 0 means no expiration.
     */
    public function __construct(string $directory, int $defaultTtl = 300)
    {
        $this->directory = rtrim($directory, '/\\');
        $this->defaultTtl = $defaultTtl;

        if (! is_dir($this->directory)) {
            mkdir($this->directory, 0775, true);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $path = $this->path($key);

        if (! file_exists($path)) {
            return $default;
        }

        $entry = $this->readEntry($path);
        if ($entry === null) {
            return $default;
        }

        if (isset($entry['e']) && $entry['e'] < time()) {
            @unlink($path);

            return $default;
        }

        return $entry['v'] ?? $default;
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $seconds = $this->resolveTtl($ttl);
        if ($ttl !== null && $seconds <= 0) {
            return $this->delete($key);
        }

        $entry = [
            'v' => $value,
            'e' => $seconds > 0 ? time() + $seconds : null,
        ];

        $path = $this->path($key);
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        try {
            $encoded = json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            return false;
        }

        return file_put_contents($path, $encoded, LOCK_EX) !== false;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $key): bool
    {
        $path = $this->path($key);
        if (file_exists($path)) {
            return @unlink($path);
        }

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function clear(): bool
    {
        $files = glob($this->directory . DIRECTORY_SEPARATOR . '*.cache') ?: [];
        foreach ($files as $file) {
            @unlink($file);
        }

        return true;
    }

    /**
     * Remove the files belonging to one endpoint and node.
     *
     * Only node prefixes are accepted: the files of every other key have a hashed name.
     *
     * @internal
     */
    public function deleteByPrefix(string $prefix): void
    {
        if (preg_match('/^opcua\.[a-f0-9]{32}\.\z/', $prefix) !== 1) {
            return;
        }

        foreach (@scandir($this->directory) ?: [] as $file) {
            if (str_starts_with($file, $prefix) && str_ends_with($file, '.cache')) {
                @unlink($this->directory . DIRECTORY_SEPARATOR . $file);
            }
        }
    }

    /**
     * @param string $path
     * @return ?array{v: mixed, e: ?int}
     */
    private function readEntry(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        try {
            $entry = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            @unlink($path);

            return null;
        }

        if (! is_array($entry) || ! array_key_exists('v', $entry) || ! array_key_exists('e', $entry)) {
            @unlink($path);

            return null;
        }

        return $entry;
    }

    /**
     * Returns the filesystem path for the given cache key.
     *
     * @param string $key
     * @return string
     */
    private function path(string $key): string
    {
        $name = preg_match('/^opcua\.[a-f0-9]{32}\.[A-Za-z0-9_.]{1,25}\z/', $key) === 1 ? $key : sha1($key);

        return $this->directory . DIRECTORY_SEPARATOR . $name . '.cache';
    }
}
