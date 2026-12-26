<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Client;

use PhpOpcua\Client\Cache\CacheCodecInterface;
use PhpOpcua\Client\Cache\FileCache;
use PhpOpcua\Client\Cache\InMemoryCache;
use PhpOpcua\Client\Event\CacheHit;
use PhpOpcua\Client\Event\CacheMiss;
use PhpOpcua\Client\Exception\CacheCorruptedException;
use PhpOpcua\Client\Types\NodeId;
use Psr\SimpleCache\CacheInterface;

/**
 * Provides runtime cache operations for the connected client.
 *
 * Handles cache lookups, invalidation, flushing, and key generation. The cache
 * is lazily initialized with an {@see InMemoryCache} if no explicit cache was
 * configured via the builder.
 */
trait ManagesCacheRuntimeTrait
{
    /**
     * Get the current cache driver, or null if caching is disabled.
     *
     * @return ?CacheInterface
     */
    public function getCache(): ?CacheInterface
    {
        $this->ensureCacheInitialized();

        return $this->cache;
    }

    /**
     * @return CacheCodecInterface
     */
    public function getCacheCodec(): CacheCodecInterface
    {
        return $this->cacheCodec;
    }

    /**
     * Invalidate cached browse results for a specific node.
     *
     * @param NodeId|string $nodeId The node whose cache entries should be invalidated.
     * @return void
     */
    public function invalidateCache(NodeId|string $nodeId): void
    {
        $this->ensureCacheInitialized();
        if ($this->cache === null) {
            return;
        }

        $prefix = $this->buildCacheKeyPrefix($this->resolveNodeId($nodeId));
        if ($this->cache instanceof InMemoryCache || $this->cache instanceof FileCache) {
            $this->cache->deleteByPrefix($prefix);

            return;
        }

        // PSR-16 cannot enumerate all parameter combinations. Retire the shared node namespace.
        $this->cache->delete($prefix);
    }

    /**
     * Flush the entire cache.
     *
     * @return void
     */
    public function flushCache(): void
    {
        $this->ensureCacheInitialized();
        if ($this->cache === null) {
            return;
        }
        $this->cache->clear();
    }

    /**
     * Build a cache key for a node-scoped entry.
     *
     * @param string $type The cache entry type.
     * @param NodeId $nodeId The target node.
     * @param string $paramsSuffix Additional parameters suffix.
     * @return string
     */
    public function buildCacheKey(string $type, NodeId $nodeId, string $paramsSuffix = ''): string
    {
        $prefix = $this->buildCacheKeyPrefix($nodeId);
        $cache = $this->getCache();
        if ($cache !== null && ! ($cache instanceof InMemoryCache || $cache instanceof FileCache)) {
            $namespace = $cache->get($prefix);
            if (! is_string($namespace)) {
                $namespace = bin2hex(random_bytes(16));
                $cache->set($prefix, $namespace);
            }

            return hash('sha256', $namespace . ':' . $type . ':' . $paramsSuffix);
        }

        return $prefix . substr(hash('sha256', $type . ':' . $paramsSuffix), 0, 25);
    }

    private function buildCacheKeyPrefix(NodeId $nodeId): string
    {
        return 'opcua.' . md5(($this->lastEndpointUrl ?? 'unknown') . "\0" . $nodeId) . '.';
    }

    /**
     * Build a simple cache key without a node scope.
     *
     * @param string $type The cache entry type.
     * @param string $paramsSuffix Additional parameters suffix.
     * @return string
     */
    public function buildSimpleCacheKey(string $type, string $paramsSuffix = ''): string
    {
        $endpointHash = md5($this->lastEndpointUrl ?? 'unknown');
        $key = sprintf('opcua:%s:%s', $endpointHash, $type);
        if ($paramsSuffix !== '') {
            $key .= ':' . $paramsSuffix;
        }

        return $key;
    }

    /**
     * Fetch a value from cache or compute it via the fetcher callable.
     *
     * @param string $key The cache key.
     * @param callable $fetcher The callable that produces the value on cache miss.
     * @param bool $useCache Whether to use cache for this fetch.
     * @return mixed
     */
    public function cachedFetch(string $key, callable $fetcher, bool $useCache): mixed
    {
        $this->ensureCacheInitialized();

        if ($useCache && $this->cache !== null) {
            $raw = $this->cache->get($key);
            $cached = $this->decodeCacheValue($key, $raw);
            if ($cached !== null) {
                $this->dispatch(fn () => new CacheHit($this, $key));

                return $cached;
            }
            $this->dispatch(fn () => new CacheMiss($this, $key));
        }

        $result = $fetcher();

        if ($useCache && $this->cache !== null) {
            $this->cache->set($key, $this->cacheCodec->encode($result));
        }

        return $result;
    }

    /**
     * @param string $key
     * @param mixed $raw
     * @return mixed
     */
    private function decodeCacheValue(string $key, mixed $raw): mixed
    {
        if ($raw === null || ! is_string($raw)) {
            return null;
        }

        try {
            return $this->cacheCodec->decode($raw);
        } catch (CacheCorruptedException) {
            $this->cache?->delete($key);

            return null;
        }
    }

    /**
     * Initialize the cache with a default InMemoryCache if not yet configured.
     *
     * @return void
     */
    public function ensureCacheInitialized(): void
    {
        if (! $this->cacheInitialized) {
            $this->cache = new InMemoryCache(300);
            $this->cacheInitialized = true;
        }
    }
}
