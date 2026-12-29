<?php

declare(strict_types=1);

use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Exception\UntrustedCertificateException;
use PhpOpcua\Client\Security\SecurityMode;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Tests\Integration\Helpers\TestHelper;
use PhpOpcua\Client\TrustStore\FileTrustStore;
use PhpOpcua\Client\TrustStore\TrustPolicy;
use PhpOpcua\Client\Types\BrowseDirection;
use PhpOpcua\Client\Types\NodeId;
use Psr\Log\AbstractLogger;

function removeTrustDirectory(string $directory): void
{
    foreach (['trusted', 'rejected'] as $name) {
        array_map('unlink', glob("{$directory}/{$name}/*.der") ?: []);
        @rmdir("{$directory}/{$name}");
    }
    @rmdir($directory);
}

describe('Security hardening', function () {

    it('connects with Aes256_Sha256_RsaPss', function (string $endpoint, SecurityMode $mode, ?array $user) {
        $builder = (new ClientBuilder())
            ->setSecurityPolicy(SecurityPolicy::Aes256Sha256RsaPss)
            ->setSecurityMode($mode)
            ->setClientCertificate(TestHelper::getClientCertPath(), TestHelper::getClientKeyPath(), TestHelper::getCaCertPath());
        if ($user !== null) {
            $builder->setUserCredentials($user['username'], $user['password']);
        }

        $client = null;
        try {
            $client = $builder->connect($endpoint);
            expect($client->read('i=2259')->getValue())->toBe(0);
        } finally {
            TestHelper::safeDisconnect($client);
        }
    })->with([
        'UA-.NETStandard' => TestHelper::ENDPOINT_ALL_SECURITY,
        'open62541' => TestHelper::ENDPOINT_ALL_SECURITY_OPEN62541,
    ])->with([
        'Sign' => SecurityMode::Sign,
        'SignAndEncrypt' => SecurityMode::SignAndEncrypt,
    ])->with([
        'anonymous' => null,
        'username' => [TestHelper::USER_ADMIN],
    ])->skip(PHP_VERSION_ID < 80500, 'Requires PHP 8.5')->group('integration');

    it('refuses a pinned self-signed server with TrustPolicy::Full, with and without a CA', function () {
        $directory = sys_get_temp_dir() . '/opcua-full-' . bin2hex(random_bytes(6));
        $store = new FileTrustStore($directory);
        $connect = fn (?string $ca, bool $autoAccept) => (new ClientBuilder())
            ->setSecurityPolicy(SecurityPolicy::Basic256Sha256)
            ->setSecurityMode(SecurityMode::SignAndEncrypt)
            ->setClientCertificate(TestHelper::getClientCertPath(), TestHelper::getClientKeyPath(), $ca)
            ->setTrustStore($store)
            ->setTrustPolicy(TrustPolicy::Full)
            ->autoAccept($autoAccept)
            ->connect(TestHelper::ENDPOINT_ALL_SECURITY);

        try {
            TestHelper::safeDisconnect($connect(null, true));

            expect($store->getTrustedCertificates())->toHaveCount(1);
            expect(fn () => $connect(null, false))->toThrow(UntrustedCertificateException::class, 'No CA certificate');
            expect(fn () => $connect(TestHelper::getCaCertPath(), false))->toThrow(UntrustedCertificateException::class, 'chain verification failed');
        } finally {
            removeTrustDirectory($directory);
        }
    })->group('integration');

    it('returns the references of the requested type from the cache', function () {
        $client = null;
        try {
            $client = TestHelper::connectNoSecurity();
            $browse = fn (int $type, bool $useCache) => array_map(
                fn ($reference) => (string) $reference->nodeId,
                $client->browse('i=2253', BrowseDirection::Forward, NodeId::numeric(0, $type), useCache: $useCache),
            );

            $components = $browse(47, true);
            $properties = $browse(46, true);

            expect($properties)->not->toBe($components);
            expect($properties)->toBe($browse(46, false));
        } finally {
            TestHelper::safeDisconnect($client);
        }
    })->group('integration');

    it('logs the session id and never the authentication token', function () {
        $logger = new class() extends AbstractLogger {
            public string $output = '';

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->output .= $message . json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            }
        };

        $client = null;
        try {
            $client = (new ClientBuilder(logger: $logger))->connect(TestHelper::ENDPOINT_NO_SECURITY);
            $token = (string) $client->getSessionState()->authenticationToken;
            $client->read('i=2259');
            $sessionId = $client->logContext()['session_id'];
            $client->reconnect();

            expect($sessionId)->toBeString()->not->toBe($token);
            expect($client->logContext()['session_id'])->toBe($sessionId);
            expect($logger->output)->toContain($sessionId)->not->toContain($token);
        } finally {
            TestHelper::safeDisconnect($client);
        }
    })->group('integration');
});
