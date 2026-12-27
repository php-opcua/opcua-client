<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Tests\Unit\Helpers;

use DateInterval;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;

/**
 * Third-party PSR-16 store: accepts only the keys every implementation must support,
 * expires entries on a clock driven by the test and records each operation.
 */
final class StrictPsr16Cache implements CacheInterface
{
    /** @var array<string, array{value: mixed, expiresAt: ?int}> */
    private array $entries = [];

    /** @var list<string> */
    public array $operations = [];

    public int $now = 0;

    public function __construct(private readonly ?int $defaultTtl = null)
    {
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_values(array_filter(array_keys($this->entries), $this->isAlive(...)));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->operations[] = 'get';

        return $this->read($key, $default);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $this->operations[] = 'set';
        $this->validate($key);
        $seconds = is_int($ttl) ? $ttl : $this->defaultTtl;
        $this->entries[$key] = ['value' => $value, 'expiresAt' => $seconds === null ? null : $this->now + $seconds];

        return true;
    }

    public function delete(string $key): bool
    {
        $this->operations[] = 'delete';
        $this->validate($key);
        unset($this->entries[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->entries = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $this->operations[] = 'getMultiple';
        foreach ($keys as $key) {
            yield $key => $this->read($key, $default);
        }
    }

    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        $this->operations[] = 'deleteMultiple';
        foreach ($keys as $key) {
            $this->validate($key);
            unset($this->entries[$key]);
        }

        return true;
    }

    public function has(string $key): bool
    {
        $this->validate($key);

        return $this->isAlive($key);
    }

    private function read(string $key, mixed $default): mixed
    {
        $this->validate($key);

        return $this->isAlive($key) ? $this->entries[$key]['value'] : $default;
    }

    private function isAlive(string $key): bool
    {
        return isset($this->entries[$key])
            && ($this->entries[$key]['expiresAt'] === null || $this->entries[$key]['expiresAt'] > $this->now);
    }

    private function validate(string $key): void
    {
        if (preg_match('/^[A-Za-z0-9_.]{1,64}\z/', $key) !== 1) {
            throw new InvalidArgumentException("Key not portable across PSR-16 stores: {$key}");
        }
    }
}
