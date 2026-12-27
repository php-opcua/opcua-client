<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Cache;

use Psr\SimpleCache\CacheInterface;

/**
 * Builds the client's cache keys and keeps node entries deletable on any PSR-16 store.
 *
 * Node keys look like `opcua.{node hash}.{operation}.{params}` and endpoint keys like
 * `opcua.e.{endpoint hash}.{operation}.{params}`. Both use only the characters and the
 * 64-character length that every PSR-16 store must accept.
 *
 * PSR-16 cannot list keys, so on stores other than the built-in ones each write also records
 * the key in a small per-node index, split into shards to keep every update cheap.
 *
 * @internal
 */
final class NodeCacheStore
{
    private const MAX_KEY_LENGTH = 64;

    private const INDEX_SHARDS = 16;

    private const INDEX_NAME = '_index.';

    private const NODE_KEY_PATTERN = '/^(opcua\.[a-f0-9]{32}\.)([A-Za-z0-9_.]+)\z/';

    /**
     * Prefix shared by every entry of one node on one endpoint.
     */
    public static function nodePrefix(string $endpointUrl, string $nodeId): string
    {
        return 'opcua.' . md5($endpointUrl . "\0" . $nodeId) . '.';
    }

    /**
     * Prefix of the entries that belong to an endpoint and not to a node.
     */
    public static function endpointPrefix(string $endpointUrl): string
    {
        return 'opcua.e.' . md5($endpointUrl) . '.';
    }

    /**
     * Append the operation and its parameters, hashing them when they do not fit in a portable key.
     */
    public static function key(string $prefix, string $type, string $params = ''): string
    {
        $tail = strtr($params === '' ? $type : $type . ':' . $params, ':', '.');
        $room = self::MAX_KEY_LENGTH - strlen($prefix);

        if (strlen($tail) <= $room && preg_match('/^[A-Za-z0-9_.]+\z/', $tail) === 1) {
            return $prefix . $tail;
        }

        $operation = substr((string) preg_replace('/[^A-Za-z0-9_]/', '_', $type), 0, 9) . '.';

        return $prefix . $operation . substr(hash('sha256', $type . "\0" . $params), 0, $room - strlen($operation));
    }

    /**
     * Operation name contained in a key built by {@see key()}, or null for any other key.
     */
    public static function operation(string $key): ?string
    {
        return preg_match('/^opcua\.(?:e\.)?[a-f0-9]{32}\.([A-Za-z0-9_]+)/', $key, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Store an encoded value and make sure {@see deleteNode()} can find it again.
     */
    public static function set(CacheInterface $cache, string $key, string $value): void
    {
        $cache->set($key, $value);

        if ($cache instanceof InMemoryCache || $cache instanceof FileCache || preg_match(self::NODE_KEY_PATTERN, $key, $matches) !== 1) {
            return;
        }

        [, $prefix, $tail] = $matches;
        $indexKey = $prefix . self::INDEX_NAME . (crc32($tail) % self::INDEX_SHARDS);
        $tails = self::parseIndex($cache->get($indexKey));
        if (! in_array($tail, $tails, true)) {
            $tails[] = $tail;
        }

        // Always written, and after the entry, so that the index never expires before what it lists.
        $cache->set($indexKey, implode(',', $tails));
    }

    /**
     * Delete every entry stored under a prefix returned by {@see nodePrefix()}.
     */
    public static function deleteNode(CacheInterface $cache, string $prefix): void
    {
        if ($cache instanceof InMemoryCache || $cache instanceof FileCache) {
            $cache->deleteByPrefix($prefix);

            return;
        }

        $indexKeys = array_map(fn (int $shard): string => $prefix . self::INDEX_NAME . $shard, range(0, self::INDEX_SHARDS - 1));
        $keys = [];
        foreach ($cache->getMultiple($indexKeys) as $index) {
            foreach (self::parseIndex($index) as $tail) {
                $keys[] = $prefix . $tail;
            }
        }

        $cache->deleteMultiple([...$keys, ...$indexKeys]);
    }

    /**
     * @return list<string>
     */
    private static function parseIndex(mixed $index): array
    {
        return is_string($index) && $index !== '' ? explode(',', $index) : [];
    }
}
