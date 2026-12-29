<?php

declare(strict_types=1);

use PhpOpcua\Client\Client;
use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Event\ClientReconnecting;
use PhpOpcua\Client\Event\RetryAttempt;
use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\Tests\Integration\Helpers\TestHelper;
use PhpOpcua\Client\Tests\Unit\Helpers\InMemoryEventDispatcher;
use PhpOpcua\Client\Transport\TcpTransport;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\StatusCode;

/**
 * Delivers every request to the server and drops the next reply when armed, as if
 * the connection had failed after the server executed the request.
 */
final class ReplyLosingTransport extends TcpTransport
{
    public bool $loseNextReply = false;

    public function receive(): string
    {
        $reply = parent::receive();
        if ($this->loseNextReply) {
            $this->loseNextReply = false;

            throw new ConnectionException('Reply lost');
        }

        return $reply;
    }
}

const RETRY_VALUE_PATH = ['TestServer', 'DataTypes', 'Scalar', 'UInt32Value'];

describe('Operation retry limits against a real server', function () {

    it('does not repeat a write whose reply was lost, and still repeats reads', function () {
        $client = null;
        $observer = null;
        try {
            $transport = new ReplyLosingTransport();
            $dispatcher = new InMemoryEventDispatcher();
            $client = (new ClientBuilder())
                ->setTransport($transport)
                ->setEventDispatcher($dispatcher)
                ->setAutoRetry(1)
                ->setOperationRetries(write: 0)
                ->connect(TestHelper::ENDPOINT_NO_SECURITY);
            $observer = TestHelper::connectNoSecurity();
            $nodeId = TestHelper::browseToNode($client, RETRY_VALUE_PATH);
            $value = random_int(1, 1_000_000);

            $transport->loseNextReply = true;
            expect(fn () => $client->write($nodeId, $value, BuiltinType::UInt32))->toThrow(ConnectionException::class, 'Reply lost');
            expect($dispatcher->getEventsOfType(RetryAttempt::class))->toBe([]);
            expect($observer->read($nodeId)->getValue())->toBe($value);

            $client->reconnect();
            $transport->loseNextReply = true;
            expect($client->read($nodeId)->getValue())->toBe($value);
            expect($dispatcher->getEventsOfType(RetryAttempt::class))->toHaveCount(1);
        } finally {
            TestHelper::safeDisconnect($client);
            TestHelper::safeDisconnect($observer);
        }
    })->group('integration');

    it('recreates an invalid session and completes the write with a limit of zero', function () {
        $client = null;
        try {
            $dispatcher = new InMemoryEventDispatcher();
            $client = (new ClientBuilder())
                ->setEventDispatcher($dispatcher)
                ->setOperationRetries(write: 0)
                ->connect(TestHelper::ENDPOINT_NO_SECURITY);
            $nodeId = TestHelper::browseToNode($client, RETRY_VALUE_PATH);
            (function () {
                $this->authenticationToken = NodeId::numeric(0, 999999);
            })->bindTo($client, Client::class)();

            expect(StatusCode::isGood($client->write($nodeId, 7, BuiltinType::UInt32)))->toBeTrue();
            expect($client->read($nodeId)->getValue())->toBe(7);
            expect($dispatcher->getEventsOfType(ClientReconnecting::class))->toHaveCount(1);
        } finally {
            TestHelper::safeDisconnect($client);
        }
    })->group('integration');
});
