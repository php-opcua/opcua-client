<?php

declare(strict_types=1);

require_once __DIR__ . '/../Client/ClientHistoryContinuationTest.php';

use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\Exception\ProtocolException;
use PhpOpcua\Client\Exception\SecurityException;
use PhpOpcua\Client\Module\ContinuationLimit;
use PhpOpcua\Client\Protocol\SessionService;
use PhpOpcua\Client\Security\MessageSecurity;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Transport\TcpTransport;
use PhpOpcua\Client\Types\NodeId;

function emptyBrowsePageResponse(int $typeId, ?string $continuationPoint): string
{
    return buildMsgResponse($typeId, function (BinaryEncoder $e) use ($continuationPoint) {
        $e->writeInt32(1);
        $e->writeUInt32(0);
        $e->writeByteString($continuationPoint);
        $e->writeInt32(0);
        $e->writeInt32(0);
    });
}

/**
 * @param class-string<Throwable> $expected
 */
function traceArgumentsOf(Closure $callback, string $expected): string
{
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        $callback();
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf($expected);
        $strings = '';
        for (; $e !== null; $e = $e->getPrevious()) {
            foreach ($e->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    $strings .= is_string($argument) ? $argument . "\n" : '';
                }
            }
        }

        return $strings;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }

    throw new LogicException('No exception thrown');
}

describe('Password in stack traces', function () {

    it('hides the password when the connection fails', function () {
        $arguments = traceArgumentsOf(
            fn () => ClientBuilder::create()->setTimeout(0.5)->setUserCredentials('operator', 'S3cret-Password')->connect('opc.tcp://127.0.0.1:1'),
            ConnectionException::class,
        );

        expect($arguments)->toContain('opc.tcp://127.0.0.1:1')->not->toContain('S3cret-Password');
    });

    it('hides the password when it cannot be encrypted', function (?string $certificate) {
        $session = new SessionService(1, 1);
        $session->setUserTokenPolicyIds('username', null, null, SecurityPolicy::Basic256Sha256->value);
        $session->setUserTokenEncryptionContext($certificate, new MessageSecurity());

        $arguments = traceArgumentsOf(
            fn () => $session->encodeActivateSessionRequest(1, NodeId::numeric(0, 1), 'operator', 'S3cret-Password', serverNonce: str_repeat('n', 32)),
            SecurityException::class,
        );

        expect($arguments)->toContain('operator')->not->toContain('S3cret-Password');
    })->with(['missing certificate' => null, 'invalid certificate' => 'not a certificate']);

    it('hides the message that could not be sent', function () {
        $arguments = traceArgumentsOf(fn () => (new TcpTransport())->send('S3cret-Password'), ConnectionException::class);

        expect($arguments)->not->toContain('S3cret-Password');
    });

    it('marks every password parameter as sensitive', function () {
        $found = 0;
        $unmarked = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../src', FilesystemIterator::SKIP_DOTS)) as $file) {
            $class = 'PhpOpcua\\Client\\' . strtr(substr($file->getPathname(), strlen(__DIR__ . '/../../../src/'), -4), '/', '\\');
            if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
                continue;
            }
            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getParameters() as $parameter) {
                    if (stripos($parameter->getName(), 'password') === false) {
                        continue;
                    }
                    $found++;
                    if ($parameter->getAttributes(SensitiveParameter::class) === []) {
                        $unmarked[] = "{$class}::{$method->getName()}";
                    }
                }
            }
        }

        expect($found)->toBeGreaterThan(5);
        expect($unmarked)->toBe([]);
    });
});

describe('Continuation points without end', function () {

    it('stops browseAll after too many empty pages', function () {
        $mock = new MockTransport();
        $mock->addResponse(emptyBrowsePageResponse(530, 'cp'));
        for ($i = 0; $i < 200; $i++) {
            $mock->addResponse(emptyBrowsePageResponse(536, 'cp'));
        }

        $client = setupConnectedClient($mock);

        expect(fn () => $client->browseAll('i=85'))->toThrow(ProtocolException::class, 'empty pages');
        expect($mock->sent)->toHaveCount(ContinuationLimit::MAX_EMPTY_PAGES);
    });

    it('stops history reads after too many empty pages', function () {
        $mock = new MockTransport();
        for ($i = 0; $i < 200; $i++) {
            $mock->addResponse(historyPageResponse([], 'cp'));
        }

        $client = setupConnectedClient($mock);

        expect(fn () => $client->historyReadRaw('ns=2;s=Counter', numValuesPerNode: 5))->toThrow(ProtocolException::class, 'empty pages');
        expect($mock->sent)->toHaveCount(ContinuationLimit::MAX_EMPTY_PAGES);
    });

    it('accepts empty pages and a reused continuation point when the data ends', function () {
        $mock = new MockTransport();
        $expected = [];
        for ($i = 0; $i < 150; $i++) {
            $mock->addResponse(historyPageResponse([], 'cp'));
            $mock->addResponse(historyPageResponse([$i], $i < 149 ? 'cp' : null));
            $expected[] = $i;
        }

        $values = setupConnectedClient($mock)->historyReadRaw('ns=2;s=Counter');

        expect(array_map(fn ($value) => $value->getValue(), $values))->toBe($expected);
    });

    it('applies the limits set on the builder', function (int $pages, int $emptyPages, ?string $error) {
        $builder = ClientBuilder::create()->setMaxPages($pages, $emptyPages);
        $property = fn (string $name) => (new ReflectionProperty($builder, $name))->getValue($builder);
        $mock = new MockTransport();
        for ($i = 0; $i < 150; $i++) {
            $mock->addResponse(historyPageResponse([], 'cp'));
        }
        $mock->addResponse(historyPageResponse([7], null));
        $client = setupConnectedClient($mock);
        setClientProperty($client, 'maxPages', $property('maxPages'));
        setClientProperty($client, 'maxEmptyPages', $property('maxEmptyPages'));

        if ($error !== null) {
            expect(fn () => $client->historyReadRaw('ns=2;s=Counter'))->toThrow(ProtocolException::class, $error);
        } else {
            expect($client->historyReadRaw('ns=2;s=Counter'))->toHaveCount(1);
        }
    })->with([
        'no limits' => [0, 0, null],
        'enough pages' => [150, 151, null],
        'few pages' => [20, 0, 'more than 20 pages'],
        'few empty pages' => [0, 3, '3 empty pages'],
    ]);

    it('refuses negative limits', function (int $pages, int $emptyPages) {
        ClientBuilder::create()->setMaxPages($pages, $emptyPages);
    })->with([[-1, 0], [0, -1]])->throws(InvalidArgumentException::class, 'cannot be negative');

    it('limits the total number of pages', function () {
        $limit = new ContinuationLimit();
        for ($i = 0; $i < ContinuationLimit::MAX_PAGES; $i++) {
            $limit->addPage(1);
        }

        expect(fn () => $limit->addPage(1))->toThrow(ProtocolException::class, 'more than 10000 pages');
    });
});
