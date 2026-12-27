<?php

declare(strict_types=1);

use PhpOpcua\Client\Cache\FileCache;
use PhpOpcua\Client\Cache\InMemoryCache;
use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Tests\Integration\Helpers\TestHelper;
use PhpOpcua\Client\Tests\Unit\Helpers\StrictPsr16Cache;
use PhpOpcua\Client\Types\NodeClass;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\QualifiedName;
use PhpOpcua\Client\Types\StatusCode;

describe('Cache invalidation against a real server', function () {

    it('shows a node added after its parent was cached', function (string $store) {
        $directory = sys_get_temp_dir() . '/opcua-invalidate-' . uniqid();
        $cache = match ($store) {
            'memory' => new InMemoryCache(),
            'file' => new FileCache($directory),
            'psr16' => new StrictPsr16Cache(),
        };
        $nodeId = NodeId::string(1, 'PhpOpcuaTest_Invalidate_' . uniqid());
        $client = null;
        $added = false;

        try {
            $client = (new ClientBuilder())->setCache($cache)->connect(TestHelper::ENDPOINT_NODE_MANAGEMENT);
            $children = fn (): array => array_map(fn ($ref) => (string) $ref->nodeId, $client->browse('i=85'));
            $children();

            $results = $client->addNodes([[
                'parentNodeId' => 'i=85',
                'referenceTypeId' => 'i=35',
                'requestedNewNodeId' => $nodeId,
                'browseName' => new QualifiedName(1, 'InvalidateTest'),
                'nodeClass' => NodeClass::Object,
                'typeDefinition' => 'i=58',
            ]]);
            $added = StatusCode::isGood($results[0]->statusCode);
            expect($added)->toBeTrue();

            expect($children())->not->toContain((string) $nodeId);
            $client->invalidateCache('i=85');
            expect($children())->toContain((string) $nodeId);
        } finally {
            if ($added) {
                $client->deleteNodes([['nodeId' => $nodeId, 'deleteTargetReferences' => true]]);
            }
            TestHelper::safeDisconnect($client);
            $cache->clear();
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    })->with(['memory', 'file', 'psr16'])->group('integration');
});
