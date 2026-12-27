<?php

declare(strict_types=1);

use PhpOpcua\Client\Cache\FileCache;
use PhpOpcua\Client\Cache\InMemoryCache;
use PhpOpcua\Client\Cache\NodeCacheStore;
use PhpOpcua\Client\Tests\Unit\Helpers\StrictPsr16Cache;

const NCS_ENDPOINT = 'opc.tcp://mock:4840';

function ncsKey(string $nodeId, string $type, string $params = ''): string
{
    return NodeCacheStore::key(NodeCacheStore::nodePrefix(NCS_ENDPOINT, $nodeId), $type, $params);
}

describe('NodeCacheStore keys', function () {

    it('keeps operation and parameters readable', function (string $type, string $params, string $tail) {
        $prefix = NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=85');

        expect(NodeCacheStore::key($prefix, $type, $params))->toBe($prefix . $tail);
    })->with([
        ['browse', '0:1:0', 'browse.0.1.0'],
        ['browseAll', '2:1:255', 'browseAll.2.1.255'],
        ['readMeta:26', '', 'readMeta.26'],
        ['writeType', '', 'writeType'],
    ]);

    it('builds keys that every PSR-16 store must accept', function (string $key) {
        expect($key)->toMatch('/^[A-Za-z0-9_.]{1,64}\z/');
    })->with([
        'resolve' => fn () => ncsKey('i=84', 'resolve', md5('Objects/Server')),
        'string node id' => fn () => ncsKey('ns=2;s={Área}/PLC\\1:@(x)', 'browseAll', '2:1:255'),
        'long node id' => fn () => ncsKey('ns=2;s=' . str_repeat('x', 4000), 'readMeta:26'),
        'custom module type' => fn () => ncsKey('i=85', 'my/custom operation: with a long name', 'a{b}'),
        'endpoints' => fn () => NodeCacheStore::key(NodeCacheStore::endpointPrefix(NCS_ENDPOINT), 'endpoints', md5(NCS_ENDPOINT)),
        'data types' => fn () => NodeCacheStore::key(NodeCacheStore::endpointPrefix(NCS_ENDPOINT), 'dataTypes', '65535'),
    ]);

    it('keeps long parameters distinct after hashing them', function () {
        $first = ncsKey('i=84', 'resolve', md5('Objects/A'));
        $second = ncsKey('i=84', 'resolve', md5('Objects/B'));

        expect($first)->not->toBe($second);
        expect($first)->toBe(ncsKey('i=84', 'resolve', md5('Objects/A')));
    });

    it('separates nodes, endpoints and scopes', function () {
        $prefixes = [
            NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=85'),
            NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=850'),
            NodeCacheStore::nodePrefix('opc.tcp://other:4840', 'i=85'),
            NodeCacheStore::endpointPrefix(NCS_ENDPOINT),
        ];

        expect(array_unique($prefixes))->toHaveCount(4);
    });

    it('recovers the operation from a key', function () {
        expect(NodeCacheStore::operation(ncsKey('i=85', 'browse', '0:1:0')))->toBe('browse');
        expect(NodeCacheStore::operation(ncsKey('i=85', 'readMeta:3')))->toBe('readMeta');
        expect(NodeCacheStore::operation(ncsKey('i=84', 'resolve', md5('Objects'))))->toBe('resolve');
        expect(NodeCacheStore::operation(NodeCacheStore::key(NodeCacheStore::endpointPrefix(NCS_ENDPOINT), 'dataTypes', 'all')))->toBe('dataTypes');
        expect(NodeCacheStore::operation('some-other-key'))->toBeNull();
    });
});

describe('NodeCacheStore on a third-party PSR-16 store', function () {

    it('deletes every entry of the node and nothing else', function () {
        $cache = new StrictPsr16Cache();
        for ($i = 0; $i < 200; $i++) {
            NodeCacheStore::set($cache, ncsKey('i=85', 'resolve', md5("Objects/{$i}")), 'path');
        }
        NodeCacheStore::set($cache, ncsKey('i=85', 'browse', '0:1:0'), 'refs');
        $before = $cache->keys();
        $other = ncsKey('i=850', 'browse', '0:1:0');
        NodeCacheStore::set($cache, $other, 'other');

        expect(count($before))->toBeGreaterThan(201);
        NodeCacheStore::deleteNode($cache, NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=85'));

        expect(array_intersect($before, $cache->keys()))->toBe([]);
        expect($cache->get($other))->toBe('other');
    });

    it('does not accumulate entries over repeated invalidations', function () {
        $cache = new StrictPsr16Cache();
        for ($i = 0; $i < 50; $i++) {
            NodeCacheStore::set($cache, ncsKey('i=85', 'browse', '0:1:0'), 'refs');
            NodeCacheStore::deleteNode($cache, NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=85'));
        }

        expect($cache->keys())->toBe([]);
    });

    it('does not grow the index when the same entry is stored again', function () {
        $cache = new StrictPsr16Cache();
        NodeCacheStore::set($cache, ncsKey('i=85', 'browse', '0:1:0'), 'refs');
        $snapshot = iterator_to_array($cache->getMultiple($cache->keys()));
        NodeCacheStore::set($cache, ncsKey('i=85', 'browse', '0:1:0'), 'refs');

        expect(iterator_to_array($cache->getMultiple($cache->keys())))->toBe($snapshot);
    });

    it('keeps the index alive as long as a refreshed entry', function () {
        $cache = new StrictPsr16Cache(defaultTtl: 10);
        $key = ncsKey('i=85', 'browse', '0:1:0');
        NodeCacheStore::set($cache, $key, 'old');
        $cache->now = 8;
        NodeCacheStore::set($cache, $key, 'new');
        $cache->now = 15;

        expect($cache->get($key))->toBe('new');
        NodeCacheStore::deleteNode($cache, NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=85'));
        expect($cache->get($key))->toBeNull();
    });

    it('does not index keys that belong to no node', function () {
        $cache = new StrictPsr16Cache();
        $endpoint = NodeCacheStore::key(NodeCacheStore::endpointPrefix(NCS_ENDPOINT), 'dataTypes', 'all');
        NodeCacheStore::set($cache, $endpoint, 'types');
        NodeCacheStore::set($cache, 'custom_key', 'value');

        expect($cache->keys())->toBe([$endpoint, 'custom_key']);
    });

    it('recovers from an unreadable index', function () {
        $cache = new StrictPsr16Cache();
        $key = ncsKey('i=85', 'browse', '0:1:0');
        NodeCacheStore::set($cache, $key, 'refs');
        [$indexKey] = array_values(array_diff($cache->keys(), [$key]));
        $cache->set($indexKey, 42);

        NodeCacheStore::set($cache, $key, 'refs');
        NodeCacheStore::deleteNode($cache, NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=85'));
        expect($cache->keys())->toBe([]);
    });
});

describe('NodeCacheStore on the built-in caches', function () {

    it('writes no index in InMemoryCache', function () {
        $cache = new InMemoryCache();
        NodeCacheStore::set($cache, ncsKey('i=85', 'browse', '0:1:0'), 'refs');
        $store = (new ReflectionProperty(InMemoryCache::class, 'store'))->getValue($cache);

        expect(array_keys($store))->toBe([ncsKey('i=85', 'browse', '0:1:0')]);
    });

    it('deletes only the files of the node, even in a directory with glob characters', function () {
        $directory = sys_get_temp_dir() . '/opcua-[node]-' . uniqid();
        $cache = new FileCache($directory);

        try {
            $browse = ncsKey('i=85', 'browse', '0:1:0');
            $resolve = ncsKey('i=85', 'resolve', md5('Objects'));
            $other = ncsKey('i=850', 'browse', '0:1:0');
            foreach ([$browse, $resolve, $other, 'custom'] as $key) {
                NodeCacheStore::set($cache, $key, 'value');
            }
            expect(array_diff(scandir($directory), ['.', '..']))->toHaveCount(4);

            NodeCacheStore::deleteNode($cache, NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=85'));

            expect($cache->get($browse))->toBeNull();
            expect($cache->get($resolve))->toBeNull();
            expect($cache->get($other))->toBe('value');
            expect($cache->get('custom'))->toBe('value');
        } finally {
            foreach (array_diff(scandir($directory), ['.', '..']) as $file) {
                unlink($directory . '/' . $file);
            }
            rmdir($directory);
        }
    });

    it('ignores a FileCache directory that no longer exists', function () {
        $directory = sys_get_temp_dir() . '/opcua-gone-' . uniqid();
        $cache = new FileCache($directory);
        rmdir($directory);

        $cache->deleteByPrefix(NodeCacheStore::nodePrefix(NCS_ENDPOINT, 'i=85'));
        expect(is_dir($directory))->toBeFalse();
    });
});
