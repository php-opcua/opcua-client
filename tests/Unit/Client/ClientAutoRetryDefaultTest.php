<?php

declare(strict_types=1);

require_once __DIR__ . '/ClientTraitsCoverageTest.php';

use PhpOpcua\Client\Event\ClientReconnecting;
use PhpOpcua\Client\Event\RetryAttempt;
use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\Tests\Unit\Helpers\InMemoryEventDispatcher;
use PhpOpcua\Client\Types\NodeId;

describe('Auto-retry default', function () {

    it('does not retry after a connection loss when autoRetry was never set', function () {
        $dispatcher = new InMemoryEventDispatcher();
        $client = setupConnectedClient(new MockTransport());
        setClientProperty($client, 'eventDispatcher', $dispatcher);

        expect($client->getAutoRetry())->toBe(0);
        expect(fn () => $client->read(NodeId::numeric(0, 2259)))->toThrow(ConnectionException::class);

        expect($dispatcher->getEventsOfType(RetryAttempt::class))->toBe([]);
        expect($dispatcher->getEventsOfType(ClientReconnecting::class))->toBe([]);
    });

    it('retries once when autoRetry is 1', function () {
        $dispatcher = new InMemoryEventDispatcher();
        $client = setupConnectedClient(new MockTransport());
        setClientProperty($client, 'eventDispatcher', $dispatcher);
        setClientProperty($client, 'autoRetry', 1);
        setClientProperty($client, 'lastEndpointUrl', 'opc.tcp://127.0.0.1:1');

        expect(fn () => $client->read(NodeId::numeric(0, 2259)))->toThrow(ConnectionException::class);

        expect($dispatcher->getEventsOfType(RetryAttempt::class))->toHaveCount(1);
        expect($dispatcher->getEventsOfType(ClientReconnecting::class))->toHaveCount(1);
    });
});

describe('Operation retry limits', function () {
    it('rejects negative limits', function () {
        (new PhpOpcua\Client\ClientBuilder())->setOperationRetries(call: -1);
    })->throws(InvalidArgumentException::class);

    it('applies the service limit when a response is lost', function (string $operation, int $global, array $limits, int $expected) {
        $dispatcher = new InMemoryEventDispatcher();
        $transport = new MockTransport();
        $client = setupConnectedClient($transport);
        $builder = (new PhpOpcua\Client\ClientBuilder())->setOperationRetries(...$limits);
        setClientProperty($client, 'operationRetries', (new ReflectionProperty($builder, 'operationRetries'))->getValue($builder));
        setClientProperty($client, 'eventDispatcher', $dispatcher);
        setClientProperty($client, 'autoRetry', $global);
        setClientProperty($client, 'batchSize', 1);

        $node = NodeId::numeric(1, 123);
        $type = PhpOpcua\Client\Types\BuiltinType::Int32;
        $item = ['nodeId' => $node, 'type' => $type, 'value' => 42];

        expect(fn () => match ($operation) {
            'read' => $client->read($node),
            'readMulti' => $client->readMulti([['nodeId' => $node]]),
            'write' => $client->write($node, 42, $type),
            'writeMulti' => $client->writeMulti([$item]),
            'batch' => $client->writeMulti([$item, $item]),
            'call' => $client->call($node, $node),
        })->toThrow(ConnectionException::class);

        expect($dispatcher->getEventsOfType(RetryAttempt::class))->toHaveCount($expected);
        if ($expected === 0) {
            expect($transport->sent)->toHaveCount(1);
        }
    })->with([
        'enable reads only' => ['read', 0, ['read' => 1], 1],
        'multi-read' => ['readMulti', 1, ['read' => 0], 0],
        'no write replay' => ['write', 1, ['write' => 0], 0],
        'multi-write' => ['writeMulti', 1, ['write' => 0], 0],
        'batch' => ['batch', 1, ['write' => 0], 0],
        'no method replay' => ['call', 1, ['call' => 0], 0],
        'inherit global' => ['call', 1, ['write' => 0], 1],
    ]);

    it('does not replay a disabled write after session expiry', function () {
        $client = setupConnectedClient(new MockTransport());
        setClientProperty($client, 'operationRetries', ['write' => 0]);
        $error = new PhpOpcua\Client\Exception\ServiceException('expired', PhpOpcua\Client\Types\StatusCode::BadSessionIdInvalid);
        expect(fn () => $client->executeWithOperationRetry('write', fn () => throw $error))->toThrow($error);
    });
});
