<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/ClientTestHelpers.php';

use PhpOpcua\Client\Client;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Exception\ProtocolException;
use PhpOpcua\Client\Exception\ServiceException;
use PhpOpcua\Client\Security\SecurityMode;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Transport\TcpTransport;

/**
 * Returns the given responses unchanged, on the connection and on its discovery probe.
 */
class RawResponseTransport extends TcpTransport
{
    /**
     * @param list<string> $responses
     */
    public function __construct(private array $responses)
    {
    }

    public function connect(string $host, int $port, null|float $timeout = null): void
    {
    }

    public function send(string $data): void
    {
    }

    public function receive(): string
    {
        return array_shift($this->responses) ?? throw new LogicException('No more responses');
    }

    public function createProbe(): TcpTransport
    {
        return $this;
    }
}

/**
 * @param list<string> $chunks
 */
function discoverFromChunks(array $chunks, int $maxMessageSize = 0): Client
{
    $client = createClientWithoutConnect();
    setClientProperty($client, 'transport', new RawResponseTransport([buildAckResponse(), buildOpnResponse(), ...$chunks]));
    setClientProperty($client, 'securityPolicy', SecurityPolicy::Basic256Sha256);
    setClientProperty($client, 'securityMode', SecurityMode::SignAndEncrypt);
    setClientProperty($client, 'maxMessageSize', $maxMessageSize);
    callClientMethod($client, 'discoverServerCertificate', ['localhost', 4840, 'opc.tcp://localhost:4840']);

    return $client;
}

/**
 * @return list<string> Chunks of an endpoint list larger than 64 KB, whose matching endpoint is the last one.
 */
function endpointListChunks(int $bodyPerChunk, int $requestId = 7): array
{
    $message = buildMsgResponse(431, function (BinaryEncoder $e) {
        $e->writeInt32(61);
        for ($i = 0; $i <= 60; $i++) {
            $e->writeString('opc.tcp://localhost:4840');
            $e->writeString('urn:server');
            $e->writeString(null);
            $e->writeByte(0x02);
            $e->writeString('Server');
            $e->writeUInt32(0);
            $e->writeString(null);
            $e->writeString(null);
            $e->writeInt32(0);
            $e->writeByteString($i < 60 ? str_repeat('x', 1500) : 'certificate-in-the-last-chunk');
            $e->writeUInt32($i < 60 ? SecurityMode::None->value : SecurityMode::SignAndEncrypt->value);
            $e->writeString($i < 60 ? SecurityPolicy::None->value : SecurityPolicy::Basic256Sha256->value);
            $e->writeInt32(0);
            $e->writeString(null);
            $e->writeByte(0);
        }
    });

    $parts = str_split(substr($message, 24), $bodyPerChunk);
    $chunks = [];
    foreach ($parts as $i => $part) {
        $chunks[] = discoveryChunk($i === array_key_last($parts) ? 'F' : 'C', $requestId, $part);
    }

    return $chunks;
}

function discoveryChunk(string $type, int $requestId, string $body): string
{
    return 'MSG' . $type . pack('V5', 24 + strlen($body), 1, 1, 1, $requestId) . $body;
}

describe('Discovery response in several chunks', function () {

    it('reassembles a response larger than 64 KB', function (int $bodyPerChunk) {
        $chunks = endpointListChunks($bodyPerChunk);
        expect(strlen(implode('', $chunks)))->toBeGreaterThan(65535);
        expect(count($chunks))->toBeGreaterThan(1);

        $client = discoverFromChunks($chunks);

        expect((new ReflectionProperty($client, 'serverCertDer'))->getValue($client))->toBe('certificate-in-the-last-chunk');
    })->with([8000, 65000]);

    it('refuses a response over the maximum message size', function () {
        expect(fn () => discoverFromChunks(endpointListChunks(8000), 20000))
            ->toThrow(ProtocolException::class, 'maximum message size of 20000 bytes');
    });

    it('refuses chunks of different requests', function () {
        $chunks = endpointListChunks(8000);
        $chunks[1] = endpointListChunks(8000, 8)[1];

        expect(fn () => discoverFromChunks($chunks))
            ->toThrow(ProtocolException::class, 'Message chunk for request 8 received while assembling request 7');
    });

    it('refuses a truncated chunk', function () {
        expect(fn () => discoverFromChunks(['MSGF' . pack('V2', 12, 1)]))->toThrow(ProtocolException::class, 'too short');
    });

    it('reports an aborted response', function () {
        $abort = discoveryChunk('A', 7, pack('V2', 0x80B80000, 9) . 'too large');

        expect(fn () => discoverFromChunks([endpointListChunks(8000)[0], $abort]))
            ->toThrow(ServiceException::class, 'Server aborted the message 0x80B80000: too large');
    });

    it('reports an error message', function () {
        expect(fn () => discoverFromChunks([buildErrMsg(0x80800000, 'busy')]))
            ->toThrow(ServiceException::class, 'Server error 0x80800000: busy');
    });
});
