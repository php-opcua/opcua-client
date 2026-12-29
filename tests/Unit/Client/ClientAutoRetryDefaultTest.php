<?php

declare(strict_types=1);

require_once __DIR__ . '/ClientTraitsCoverageTest.php';

use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Event\ClientReconnecting;
use PhpOpcua\Client\Event\RetryAttempt;
use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\Exception\ServiceException;
use PhpOpcua\Client\Kernel\RetryOperation;
use PhpOpcua\Client\Tests\Unit\Helpers\InMemoryEventDispatcher;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\StatusCode;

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

    it('rejects negative limits', function (array $limits) {
        expect(fn () => (new ClientBuilder())->setOperationRetries(...$limits))->toThrow(InvalidArgumentException::class);
    })->with([
        'read' => [['read' => -1]],
        'write' => [['write' => -1]],
        'call' => [['read' => 3, 'call' => -1]],
    ]);

    it('replaces the previous limits on every call and leaves the global limit alone', function () {
        $builder = (new ClientBuilder())->setAutoRetry(2);
        $limits = fn () => (new ReflectionProperty($builder, 'operationRetries'))->getValue($builder);

        expect($builder->setOperationRetries(read: 3, write: 0))->toBe($builder);
        expect($limits())->toBe(['read' => 3, 'write' => 0]);
        $builder->setOperationRetries(call: 1);
        expect($limits())->toBe(['call' => 1]);
        $builder->setOperationRetries();
        expect($limits())->toBe([]);
        expect($builder->getAutoRetry())->toBe(2);
    });

    it('applies the operation limit when a reply is lost', function (string $operation, int $global, array $limits, int $expected) {
        $dispatcher = new InMemoryEventDispatcher();
        $transport = new MockTransport();
        $client = setupConnectedClient($transport);
        setClientProperty($client, 'operationRetries', $limits);
        setClientProperty($client, 'eventDispatcher', $dispatcher);
        setClientProperty($client, 'autoRetry', $global);
        setClientProperty($client, 'batchSize', $operation === 'batch' ? 1 : null);

        $node = NodeId::numeric(1, 123);
        $item = ['nodeId' => $node, 'type' => BuiltinType::Int32, 'value' => 42];

        expect(fn () => match ($operation) {
            'read' => $client->read($node),
            'readMulti' => $client->readMulti([['nodeId' => $node]]),
            'write' => $client->write($node, 42, BuiltinType::Int32),
            'writeMulti' => $client->writeMulti([$item]),
            'batch' => $client->writeMulti([$item, $item]),
            'call' => $client->call($node, $node),
            'browse' => $client->browse($node, useCache: false),
        })->toThrow(ConnectionException::class);

        expect($dispatcher->getEventsOfType(RetryAttempt::class))->toHaveCount($expected);
        if ($expected === 0) {
            expect($transport->sent)->toHaveCount(1);
        }
    })->with([
        'read limit above the global one' => ['read', 0, ['read' => 1], 1],
        'no read retry' => ['read', 1, ['read' => 0], 0],
        'no readMulti retry' => ['readMulti', 1, ['read' => 0], 0],
        'no write replay' => ['write', 1, ['write' => 0], 0],
        'no writeMulti replay' => ['writeMulti', 1, ['write' => 0], 0],
        'no batch replay' => ['batch', 1, ['write' => 0], 0],
        'no method replay' => ['call', 1, ['call' => 0], 0],
        'other limits do not apply' => ['call', 1, ['write' => 0], 1],
        'no limits' => ['write', 1, [], 1],
        'browse follows the global limit' => ['browse', 1, ['read' => 0, 'write' => 0, 'call' => 0], 1],
    ]);

    it('uses the global limit for an operation without a type', function () {
        $dispatcher = new InMemoryEventDispatcher();
        $client = setupConnectedClient(new MockTransport());
        setClientProperty($client, 'operationRetries', ['read' => 0, 'write' => 0, 'call' => 0]);
        setClientProperty($client, 'eventDispatcher', $dispatcher);
        setClientProperty($client, 'autoRetry', 1);

        expect(fn () => $client->executeWithRetry(fn () => throw new ConnectionException('lost')))->toThrow(ConnectionException::class);
        expect($dispatcher->getEventsOfType(RetryAttempt::class))->toHaveCount(1);
    });

    it('recreates an expired session even with a limit of zero', function () {
        $dispatcher = new InMemoryEventDispatcher();
        $client = setupConnectedClient(new MockTransport());
        setClientProperty($client, 'operationRetries', ['write' => 0]);
        setClientProperty($client, 'eventDispatcher', $dispatcher);
        setClientProperty($client, 'lastEndpointUrl', 'opc.tcp://127.0.0.1:1');
        $expired = new ServiceException('expired', StatusCode::BadSessionIdInvalid);

        expect(fn () => $client->executeWithRetry(fn () => throw $expired, RetryOperation::Write))->toThrow(ConnectionException::class);

        expect($dispatcher->getEventsOfType(ClientReconnecting::class))->toHaveCount(1);
        expect($dispatcher->getEventsOfType(RetryAttempt::class))->toBe([]);
    });

    it('does not recreate an expired session when setRecreateExpiredSession() is off', function () {
        $client = setupConnectedClient(new MockTransport());
        setClientProperty($client, 'operationRetries', ['write' => 3]);
        setClientProperty($client, 'recreateExpiredSession', false);
        $expired = new ServiceException('expired', StatusCode::BadSessionIdInvalid);

        expect(fn () => $client->executeWithRetry(fn () => throw $expired, RetryOperation::Write))->toThrow($expired);
    });
});
