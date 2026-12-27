<?php

declare(strict_types=1);

use PhpOpcua\Client\Cache\FileCache;
use PhpOpcua\Client\Cache\InMemoryCache;
use PhpOpcua\Client\Client;
use PhpOpcua\Client\Event\CacheHit;
use PhpOpcua\Client\Event\CacheMiss;
use PhpOpcua\Client\Tests\Unit\Helpers\InMemoryEventDispatcher;
use PhpOpcua\Client\Tests\Unit\Helpers\StrictPsr16Cache;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\NodeId;
use Psr\SimpleCache\CacheInterface;

/**
 * @param list<string> $responses
 * @return array{0: Client, 1: CacheMockTransport}
 */
function invalidationClient(CacheInterface $cache, array $responses): array
{
    $transport = new CacheMockTransport();
    array_map($transport->addResponse(...), $responses);
    $client = setupCacheConnectedClient($transport);
    setCacheClientProperty($client, 'cache', $cache);
    setCacheClientProperty($client, 'cacheInitialized', true);
    setCacheClientProperty($client, 'readMetadataCache', true);

    return [$client, $transport];
}

dataset('cache stores', [
    'InMemoryCache' => [fn (): CacheInterface => new InMemoryCache()],
    'FileCache' => [fn (): CacheInterface => new FileCache($this->directory)],
    'third-party PSR-16' => [fn (): CacheInterface => new StrictPsr16Cache()],
]);

describe('invalidateCache', function () {

    beforeEach(function () {
        $this->directory = sys_get_temp_dir() . '/opcua-invalidate-' . uniqid();
    });

    afterEach(function () {
        if (is_dir($this->directory)) {
            (new FileCache($this->directory))->clear();
            rmdir($this->directory);
        }
    });

    it('contacts the server again for every browse variant of exactly one node', function (CacheInterface $cache) {
        [$client, $transport] = invalidationClient($cache, array_fill(0, 7, cacheBrowseResponseMsg()));
        $node = NodeId::numeric(0, 85);
        $other = NodeId::numeric(0, 850);
        $variants = function () use ($client, $node): void {
            $client->browse($node);
            $client->browse($node, includeSubtypes: false);
            $client->browseAll($node);
        };

        $variants();
        $client->browse($other);
        $variants();
        expect($transport->sent)->toHaveCount(4);

        $client->invalidateCache($node);
        $client->browse($other);
        expect($transport->sent)->toHaveCount(4);
        $variants();
        expect($transport->sent)->toHaveCount(7);
    })->with('cache stores');

    it('covers string node ids', function (CacheInterface $cache) {
        [$client, $transport] = invalidationClient($cache, array_fill(0, 2, cacheBrowseResponseMsg()));

        $client->browse('ns=2;s={Line}/PLC:1');
        $client->invalidateCache('ns=2;s={Line}/PLC:1');
        $client->browse('ns=2;s={Line}/PLC:1');

        expect($transport->sent)->toHaveCount(2);
    })->with('cache stores');

    it('covers resolved paths through their starting node', function (CacheInterface $cache) {
        [$client, $transport] = invalidationClient($cache, array_fill(0, 2, cacheResolveResponseMsg()));

        $client->resolveNodeId('/Objects/Server');
        $client->resolveNodeId('/Objects/Server');
        expect($transport->sent)->toHaveCount(1);

        $client->invalidateCache('i=84');
        $client->resolveNodeId('/Objects/Server');
        expect($transport->sent)->toHaveCount(2);
    })->with('cache stores');

    it('covers metadata, including values stored by a refresh', function (CacheInterface $cache) {
        [$client] = invalidationClient($cache, array_map(readResponseMsgString(...), ['first', 'refreshed', 'after']));

        expect($client->read('i=2253', 3)->getValue())->toBe('first');
        expect($client->read('i=2253', 3, refresh: true)->getValue())->toBe('refreshed');
        expect($client->read('i=2253', 3)->getValue())->toBe('refreshed');

        $client->invalidateCache('i=2253');
        expect($client->read('i=2253', 3)->getValue())->toBe('after');
    })->with('cache stores');

    it('covers metadata first stored by a refresh', function (CacheInterface $cache) {
        [$client] = invalidationClient($cache, array_map(readResponseMsgString(...), ['refreshed', 'after']));

        $client->read('i=2253', 3, refresh: true);
        $client->invalidateCache('i=2253');
        expect($client->read('i=2253', 3)->getValue())->toBe('after');
    })->with('cache stores');

    it('covers a detected write type', function (CacheInterface $cache) {
        $read = readResponseMsgTyped(BuiltinType::Int32, 1);
        [$client, $transport] = invalidationClient($cache, [$read, writeResponseMsg(), writeResponseMsg(), $read, writeResponseMsg()]);

        $client->write('ns=2;i=1', 1);
        $client->write('ns=2;i=1', 2);
        expect($transport->sent)->toHaveCount(3);

        $client->invalidateCache('ns=2;i=1');
        $client->write('ns=2;i=1', 3);
        expect($transport->sent)->toHaveCount(5);
    })->with('cache stores');

    it('covers write types prefetched for a batch', function (CacheInterface $cache) {
        [$client, $transport] = invalidationClient($cache, [
            readMultiResponseMsg([BuiltinType::Int32, BuiltinType::Int32]),
            writeMultiResponseMsg(2),
            readResponseMsgTyped(BuiltinType::Int32, 1),
            writeResponseMsg(),
            writeResponseMsg(),
        ]);

        $client->writeMulti([['nodeId' => 'ns=2;i=1', 'value' => 1], ['nodeId' => 'ns=2;i=2', 'value' => 2]]);
        expect($transport->sent)->toHaveCount(2);

        $client->invalidateCache('ns=2;i=1');
        $client->write('ns=2;i=1', 3);
        expect($transport->sent)->toHaveCount(4);
        $client->write('ns=2;i=2', 4);
        expect($transport->sent)->toHaveCount(5);
    })->with('cache stores');

    it('is seen by another client sharing the same store', function (CacheInterface $cache) {
        [$first, $firstTransport] = invalidationClient($cache, array_fill(0, 2, cacheBrowseResponseMsg()));
        [$second, $secondTransport] = invalidationClient($cache, []);

        $first->browse('i=85');
        $second->browse('i=85');
        expect($secondTransport->sent)->toHaveCount(0);

        $second->invalidateCache('i=85');
        $first->browse('i=85');
        expect($firstTransport->sent)->toHaveCount(2);
    })->with('cache stores');

    it('leaves the same node of another endpoint cached', function (CacheInterface $cache) {
        [$first] = invalidationClient($cache, [cacheBrowseResponseMsg()]);
        [$second, $secondTransport] = invalidationClient($cache, [cacheBrowseResponseMsg()]);
        setCacheClientProperty($second, 'lastEndpointUrl', 'opc.tcp://other:4840');

        $first->browse('i=85');
        $second->browse('i=85');
        $first->invalidateCache('i=85');
        $second->browse('i=85');

        expect($secondTransport->sent)->toHaveCount(1);
    })->with('cache stores');

    it('accepts a node that was never cached', function (CacheInterface $cache) {
        [$client, $transport] = invalidationClient($cache, []);
        $client->invalidateCache('i=85');

        expect($transport->sent)->toHaveCount(0);
    })->with('cache stores');
});

describe('Client cache on a third-party PSR-16 store', function () {

    it('serves a cached browse with a single lookup', function () {
        $cache = new StrictPsr16Cache();
        [$client] = invalidationClient($cache, [cacheBrowseResponseMsg()]);
        $client->browse('i=85');

        $cache->operations = [];
        $client->browse('i=85');
        expect($cache->operations)->toBe(['get']);
    });

    it('does not touch the store when building a key', function () {
        $cache = new StrictPsr16Cache();
        [$client] = invalidationClient($cache, []);
        $client->buildCacheKey('browse', NodeId::numeric(0, 85), '0:1:0');
        $client->buildSimpleCacheKey('dataTypes', 'all');

        expect($cache->operations)->toBe([]);
    });

    it('leaves nothing behind after invalidating', function () {
        $cache = new StrictPsr16Cache();
        [$client] = invalidationClient($cache, array_fill(0, 20, cacheBrowseResponseMsg()));
        for ($i = 0; $i < 20; $i++) {
            $client->browse('i=85');
            $client->invalidateCache('i=85');
        }

        expect($cache->keys())->toBe([]);
    });

    it('uses portable keys for endpoint discovery', function () {
        $cache = new StrictPsr16Cache();
        [$client] = invalidationClient($cache, [discEndpointsResponse([])]);
        $client->getEndpoints('opc.tcp://mock:4840');
        $client->getEndpoints('opc.tcp://mock:4840');

        expect($cache->keys())->toHaveCount(1);
    });
});

describe('Cache events', function () {

    it('name the operation and the node', function () {
        [$client] = invalidationClient(new InMemoryCache(), [cacheBrowseResponseMsg(), cacheResolveResponseMsg()]);
        $dispatcher = new InMemoryEventDispatcher();
        setCacheClientProperty($client, 'eventDispatcher', $dispatcher);

        $client->browse('ns=2;s=Line');
        $client->browse('ns=2;s=Line');
        $client->resolveNodeId('/Objects/Server');

        $events = array_values(array_filter($dispatcher->getEvents(), fn (object $e) => $e instanceof CacheHit || $e instanceof CacheMiss));
        expect(array_map(fn (object $e) => [$e::class, $e->operation, (string) $e->nodeId], $events))->toBe([
            [CacheMiss::class, 'browse', 'ns=2;s=Line'],
            [CacheHit::class, 'browse', 'ns=2;s=Line'],
            [CacheMiss::class, 'resolve', 'i=84'],
        ]);
    });

    it('have no node for endpoint-wide entries and no details for custom keys', function () {
        [$client] = invalidationClient(new InMemoryCache(), []);
        $dispatcher = new InMemoryEventDispatcher();
        setCacheClientProperty($client, 'eventDispatcher', $dispatcher);

        $client->buildCacheKey('browse', NodeId::numeric(0, 85));
        $client->cachedFetch($client->buildSimpleCacheKey('dataTypes', 'all'), fn () => 1, true);
        $client->cachedFetch('custom', fn () => 1, true);

        expect(array_map(fn (object $e) => [$e->operation, $e->nodeId], $dispatcher->getEvents()))->toBe([['dataTypes', null], [null, null]]);
    });
});
