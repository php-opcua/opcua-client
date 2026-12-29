<?php

declare(strict_types=1);

require_once __DIR__ . '/../Client/ClientChunkedResponseTest.php';
require_once __DIR__ . '/../Client/ClientLoggerTest.php';

use PhpOpcua\Client\Cache\InMemoryCache;
use PhpOpcua\Client\Cache\WireCacheCodec;
use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Encoding\ExtensionObjectCodec;
use PhpOpcua\Client\Exception\CacheCorruptedException;
use PhpOpcua\Client\Exception\ConfigurationException;
use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\Exception\EncodingException;
use PhpOpcua\Client\Exception\ProtocolException;
use PhpOpcua\Client\Exception\SecurityException;
use PhpOpcua\Client\Exception\ServiceException;
use PhpOpcua\Client\Protocol\HelloMessage;
use PhpOpcua\Client\Protocol\SecureChannelResponse;
use PhpOpcua\Client\Protocol\SessionService;
use PhpOpcua\Client\Repository\ExtensionObjectRepository;
use PhpOpcua\Client\Security\CertificateManager;
use PhpOpcua\Client\Security\MessageSecurity;
use PhpOpcua\Client\Security\SecureChannel;
use PhpOpcua\Client\Security\SecurityMode;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Types\BrowseDirection;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\StatusCode;
use PhpOpcua\Client\Wire\WireTypeRegistry;

function weakServerCertificate(): string
{
    $key = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['CN' => 'weak'], $key), null, $key, 1), $pem);

    return base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
}

function plainOpenSecureChannelResponse(int $statusCode): string
{
    $encoder = new BinaryEncoder();
    $encoder->writeString(SecurityPolicy::None->value);
    $encoder->writeByteString(null);
    $encoder->writeByteString(null);
    $encoder->writeUInt32(1);
    $encoder->writeUInt32(1);
    $encoder->writeNodeId(NodeId::numeric(0, 397));
    $encoder->writeInt64(0);
    $encoder->writeUInt32(1);
    $encoder->writeUInt32($statusCode);

    return $encoder->getBuffer();
}

describe('Aes256_Sha256_RsaPss', function () {

    it('signs with RSA-PSS and encrypts with OAEP-SHA256', function () {
        $cm = new CertificateManager();
        $pair = $cm->generateSelfSignedCertificate();
        $security = new MessageSecurity($cm);
        $policy = SecurityPolicy::Aes256Sha256RsaPss;

        $signature = $security->asymmetricSign('data', $pair['privateKey'], $policy);
        expect($security->asymmetricVerify('data', $signature, $pair['certDer'], $policy))->toBeTrue();
        expect($security->asymmetricVerify('other', $signature, $pair['certDer'], $policy))->toBeFalse();
        expect($security->asymmetricVerify('data', $signature, $pair['certDer'], SecurityPolicy::Basic256Sha256))->toBeFalse();

        $plain = random_bytes(400);
        $encrypted = $security->asymmetricEncrypt($plain, $pair['certDer'], $policy);
        expect($security->asymmetricDecrypt($encrypted, $pair['privateKey'], $policy))->toBe($plain);
    })->skip(PHP_VERSION_ID < 80500, 'Requires PHP 8.5');

    it('explains that it needs PHP 8.5', function () {
        $pair = (new CertificateManager())->generateSelfSignedCertificate();

        (new MessageSecurity(new CertificateManager()))->asymmetricSign('data', $pair['privateKey'], SecurityPolicy::Aes256Sha256RsaPss);
    })->skip(PHP_VERSION_ID >= 80500, 'Only before PHP 8.5')->throws(SecurityException::class, 'requires PHP 8.5');
});

describe('OpenSecureChannel checks', function () {

    it('reports a bad status instead of reading the rest of the response', function () {
        $decoder = new BinaryDecoder(plainOpenSecureChannelResponse(StatusCode::BadUserAccessDenied));

        try {
            SecureChannelResponse::decode($decoder);
            $this->fail('No exception');
        } catch (ServiceException $e) {
            expect($e->getStatusCode())->toBe(StatusCode::BadUserAccessDenied);
        }
    });

    it('reports a bad status through SecureChannel', function () {
        $message = 'OPNF' . pack('V', 0) . pack('V', 1) . plainOpenSecureChannelResponse(StatusCode::BadUserAccessDenied);

        (new SecureChannel(SecurityPolicy::None, SecurityMode::None))->processOpenSecureChannelResponse($message);
    })->throws(ServiceException::class, 'OpenSecureChannel failed');

    it('warns about a server key shorter than the policy minimum', function (Closure $certificate, int $warnings) {
        $client = createClientWithoutConnect();
        $logger = new TestLogger();
        setClientProperty($client, 'logger', $logger);
        setClientProperty($client, 'securityPolicy', SecurityPolicy::Basic256Sha256);
        setClientProperty($client, 'serverCertDer', $certificate());

        (new ReflectionMethod($client, 'warnAboutShortServerKey'))->invoke($client);

        expect(array_column($logger->logs, 0))->toBe(array_fill(0, $warnings, 'warning'));
    })->with([
        '1024 bits' => [fn () => weakServerCertificate(), 1],
        '2048 bits' => [fn () => (new CertificateManager())->generateSelfSignedCertificate()['certDer'], 0],
    ]);
});

describe('ECC user certificate', function () {

    it('sends the raw signature that OPC UA requires', function () {
        $cm = new CertificateManager();
        $user = $cm->generateSelfSignedCertificate('urn:user', 'prime256v1');
        $server = $cm->generateSelfSignedCertificate('urn:server', 'prime256v1');
        $policy = SecurityPolicy::EccNistP256;
        $channel = new SecureChannel($policy, SecurityMode::Sign, $user['certDer'], $user['privateKey'], $server['certDer']);
        $encoder = new BinaryEncoder();

        (new ReflectionMethod(SessionService::class, 'writeUserTokenSignature'))
            ->invoke(new SessionService(1, 1, $channel), $encoder, $user['privateKey'], 'nonce');

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readString())->toBe($policy->getAsymmetricSignatureUri());
        $signature = $decoder->readByteString();
        expect(strlen($signature))->toBe(64);
        $security = new MessageSecurity($cm);
        expect($security->asymmetricVerify($server['certDer'] . 'nonce', $security->ecdsaRawToDer($signature, 32), $user['certDer'], $policy))->toBeTrue();
    });
});

describe('Resource limits', function () {

    it('limits the nesting of skipped diagnostics', function () {
        (new BinaryDecoder(str_repeat("\x20", 100_000)))->skipDiagnosticInfo();
    })->throws(EncodingException::class, 'Maximum nesting depth');

    it('still skips diagnostics with a few levels', function () {
        $decoder = new BinaryDecoder(str_repeat("\x20", 60) . "\x00rest");
        $decoder->skipDiagnosticInfo();

        expect($decoder->getRemainingLength())->toBe(4);
    });

    it('limits the nesting of decoded extension objects', function () {
        $repository = new ExtensionObjectRepository();
        $repository->register(NodeId::numeric(0, 5), new class() implements ExtensionObjectCodec {
            public function decode(BinaryDecoder $decoder): object|array
            {
                return ['inner' => $decoder->readExtensionObject()];
            }

            public function encode(BinaryEncoder $encoder, mixed $value): void
            {
            }
        });

        (new BinaryDecoder(str_repeat("\x00\x05\x01" . pack('V', 1_000_000), 100), $repository))->readExtensionObject();
    })->throws(EncodingException::class, 'Maximum nesting depth');

    it('stops assembling a response over the maximum size and closes the connection', function () {
        $transport = new ScriptedChunkTransport();
        foreach (range(1, 50) as $ignored) {
            $transport->then(fn (int $requestId) => messageChunk('C', str_repeat("\0", 12) . pack('V', $requestId) . str_repeat('x', 1000)));
        }
        $client = setupConnectedClient($transport);
        setClientProperty($client, 'maxMessageSize', 5000);

        expect(fn () => $client->read('i=2258'))->toThrow(ProtocolException::class, 'maximum message size of 5000 bytes');
        expect($client->isConnected())->toBeFalse();
        expect(fn () => $client->read('i=2258'))->toThrow(ConnectionException::class);
    });

    it('accepts any size when the limit is 0', function () {
        $value = str_repeat('0123456789', 200);
        $chunks = [];
        $transport = (new ScriptedChunkTransport())->then(function (int $requestId) use (&$chunks, $value) {
            $chunks = chunkMessage(readResponseWithString($value), $requestId, 1500);

            return array_shift($chunks);
        });
        $transport->then(function () use (&$chunks) {
            return array_shift($chunks);
        });
        $client = setupConnectedClient($transport);
        setClientProperty($client, 'maxMessageSize', 0);

        expect($client->read('i=2258')->getValue())->toBe($value);
    });

    it('configures the maximum size on the builder', function () {
        $builder = new ClientBuilder();
        $size = new ReflectionProperty($builder, 'maxMessageSize');

        expect($size->getValue($builder))->toBe(HelloMessage::DEFAULT_MAX_MESSAGE_SIZE);
        expect($builder->setMaxMessageSize(1024))->toBe($builder);
        expect($size->getValue($builder))->toBe(1024);
        expect(fn () => $builder->setMaxMessageSize(-1))->toThrow(InvalidArgumentException::class);
    });
});

describe('Client state and cache', function () {

    it('never logs the authentication token', function () {
        $client = setupConnectedClient(new MockTransport());
        $logger = new TestLogger();
        setClientProperty($client, 'logger', $logger);
        setClientProperty($client, 'authenticationToken', NodeId::string(1, 'secret-token'));
        setClientProperty($client, 'sessionId', 'ns=1;i=77');

        expect($client->logContext()['session_id'])->toBe('ns=1;i=77');
        try {
            $client->read('i=2258');
        } catch (ConnectionException) {
        }
        expect($logger->logs)->not->toBeEmpty();
        expect(json_encode($logger->logs, JSON_PARTIAL_OUTPUT_ON_ERROR))->not->toContain('secret-token');
    });

    it('is not connected after a reconnect that fails for any reason', function () {
        $client = setupConnectedClient(new MockTransport());
        setClientProperty($client, 'lastEndpointUrl', 'not a url');

        expect($client->isConnected())->toBeTrue();
        expect(fn () => $client->reconnect())->toThrow(ConfigurationException::class);
        expect($client->isConnected())->toBeFalse();
        expect(fn () => $client->read('i=2258'))->toThrow(ConnectionException::class);
    });

    it('caches browse results per reference type', function (string $method) {
        $transport = new MockTransport();
        foreach (range(1, 3) as $ignored) {
            $transport->addResponse(browseResponseMsg());
        }
        $client = setupConnectedClient($transport);
        setClientProperty($client, 'cache', new InMemoryCache());
        setClientProperty($client, 'cacheInitialized', true);
        $browse = fn (?int $type) => $client->{$method}('i=85', BrowseDirection::Forward, $type === null ? null : NodeId::numeric(0, $type));

        foreach ([null, 46, 47, null, 46, 47] as $type) {
            $browse($type);
        }

        expect($transport->sent)->toHaveCount(3);
    })->with(['browse', 'browseAll']);

    it('treats cached values that no longer decode as corrupted', function (string $json) {
        $registry = new WireTypeRegistry();
        $registry->registerEnum(BuiltinType::class);
        $registry->register(NodeId::class);

        (new WireCacheCodec($registry))->decode('opcua.wire.v1:' . $json);
    })->with([
        'unknown enum value' => ['{"__t":"BuiltinType","v":999}'],
        'enum value of the wrong type' => ['{"__t":"BuiltinType","v":[]}'],
        'object with missing fields' => ['{"__t":"NodeId"}'],
    ])->throws(CacheCorruptedException::class);
});
