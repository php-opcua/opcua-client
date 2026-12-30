<?php

declare(strict_types=1);

use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Encoding\ExtensionObjectCodec;
use PhpOpcua\Client\Repository\ExtensionObjectRepository;
use PhpOpcua\Client\Repository\GeneratedTypeRegistrar;
use PhpOpcua\Client\Tests\Integration\Helpers\TestHelper;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\StatusCode;
use PhpOpcua\Client\Types\Variant;

enum LiveServerState: int
{
    case Running = 0;
    case Failed = 1;
}

final readonly class LivePoint
{
    public function __construct(public float $x, public float $y, public float $z)
    {
    }
}

final class LivePointCodec implements ExtensionObjectCodec
{
    public function decode(BinaryDecoder $decoder): LivePoint
    {
        return new LivePoint($decoder->readDouble(), $decoder->readDouble(), $decoder->readDouble());
    }

    public function encode(BinaryEncoder $encoder, mixed $value): void
    {
        $encoder->writeDouble($value->x);
        $encoder->writeDouble($value->y);
        $encoder->writeDouble($value->z);
    }
}

describe('Typed values with a real server', function () {

    it('reads an enumeration as the enum mapped to its DataType', function () {
        $registrar = new class() implements GeneratedTypeRegistrar {
            public function registerCodecs(ExtensionObjectRepository $repository): void
            {
            }

            public function getEnumMappings(): array
            {
                return ['i=852' => LiveServerState::class];
            }

            public function dependencyRegistrars(): array
            {
                return [];
            }
        };
        $client = null;
        try {
            $client = (new ClientBuilder())->loadGeneratedTypes($registrar)->connect(TestHelper::ENDPOINT_NO_SECURITY);

            expect($client->read('i=2259')->getValue())->toBe(LiveServerState::Running);
        } finally {
            TestHelper::safeDisconnect($client);
        }
    })->group('integration');

    it('writes a DTO and passes it to a method', function () {
        $client = null;
        try {
            $client = TestHelper::connectNoSecurity();
            $node = TestHelper::browseToNode($client, ['TestServer', 'ExtensionObjects', 'PointValue']);
            $original = $client->read($node)->getValue();
            $client->getExtensionObjectRepository()->register($original->typeId, new LivePointCodec());

            try {
                $point = new LivePoint(7.5, -1.0, 3.25);
                expect($client->write($node, $point))->toBe(StatusCode::Good);
                expect($client->read($node)->getValue())->toEqual($point);
            } finally {
                $client->write($node, $original, BuiltinType::ExtensionObject);
            }

            $methods = TestHelper::browseToNode($client, ['TestServer', 'Methods']);
            $echo = TestHelper::browseToNode($client, ['TestServer', 'Methods', 'Echo']);
            $result = $client->call($methods, $echo, [new Variant(BuiltinType::ExtensionObject, $point)]);
            expect($result->outputArguments[0]->value->value)->toEqual($point);
        } finally {
            TestHelper::safeDisconnect($client);
        }
    })->group('integration');
});
