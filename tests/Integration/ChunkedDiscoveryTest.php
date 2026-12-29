<?php

declare(strict_types=1);

use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Security\SecurityMode;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Tests\Integration\Helpers\TestHelper;
use PhpOpcua\Client\Transport\TcpTransport;

/**
 * Announces the smallest receive buffer allowed by OPC UA, so that the server splits its responses.
 */
class SmallBufferTransport extends TcpTransport
{
    public int $partialChunks = 0;

    public ?SmallBufferTransport $probe = null;

    public function send(string $data): void
    {
        parent::send(str_starts_with($data, 'HEL') ? substr_replace($data, pack('V', 8192), 12, 4) : $data);
    }

    public function receive(): string
    {
        $chunk = parent::receive();
        $this->partialChunks += str_starts_with($chunk, 'MSGC') ? 1 : 0;

        return $chunk;
    }

    public function createProbe(): TcpTransport
    {
        return $this->probe = new self();
    }
}

describe('Discovery response in several chunks', function () {

    it('connects when the server splits the endpoint list', function (string $endpoint) {
        $transport = new SmallBufferTransport();
        $client = null;
        try {
            $client = (new ClientBuilder())
                ->setTransport($transport)
                ->setSecurityPolicy(SecurityPolicy::Basic256Sha256)
                ->setSecurityMode(SecurityMode::SignAndEncrypt)
                ->setClientCertificate(TestHelper::getClientCertPath(), TestHelper::getClientKeyPath(), TestHelper::getCaCertPath())
                ->setMaxPages(50, 5)
                ->setUserCredentials(TestHelper::USER_ADMIN['username'], TestHelper::USER_ADMIN['password'])
                ->connect($endpoint);

            expect($transport->probe?->partialChunks)->toBeGreaterThan(0);
            expect($client->read('i=2259')->getValue())->toBe(0);
            expect([$client->getMaxPages(), $client->getMaxEmptyPages()])->toBe([50, 5]);
        } finally {
            TestHelper::safeDisconnect($client);
        }
    })->with([
        'UA-.NETStandard' => TestHelper::ENDPOINT_ALL_SECURITY,
        'open62541' => TestHelper::ENDPOINT_ALL_SECURITY_OPEN62541,
    ])->group('integration');
});
