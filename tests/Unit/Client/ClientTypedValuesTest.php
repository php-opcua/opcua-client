<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/ClientTestHelpers.php';

use PhpOpcua\Client\Client;
use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Encoding\ExtensionObjectCodec;
use PhpOpcua\Client\Exception\EncodingException;
use PhpOpcua\Client\Repository\ExtensionObjectRepository;
use PhpOpcua\Client\Types\AttributeId;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\ExtensionObject;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\Variant;

enum TypedMode: int
{
    case Manual = 1;
    case Automatic = 2;
}

final class TypedPoint
{
    public function __construct(public int $x, public int $y)
    {
    }
}

final class TypedPointCodec implements ExtensionObjectCodec
{
    public function decode(BinaryDecoder $decoder): TypedPoint
    {
        return new TypedPoint($decoder->readInt32(), $decoder->readInt32());
    }

    public function encode(BinaryEncoder $encoder, mixed $value): void
    {
        $encoder->writeInt32($value->x);
        $encoder->writeInt32($value->y);
    }
}

final class TypedArrayCodec implements ExtensionObjectCodec
{
    public function decode(BinaryDecoder $decoder): array
    {
        return ['v' => $decoder->readInt32()];
    }

    public function encode(BinaryEncoder $encoder, mixed $value): void
    {
        $encoder->writeInt32($value['v']);
    }
}

const TYPED_POINT_ID = 5001;
const TYPED_ARRAY_ID = 5002;

function typedClient(MockTransport $mock): Client
{
    $client = setupConnectedClient($mock);
    $client->getExtensionObjectRepository()->register(NodeId::numeric(2, TYPED_ARRAY_ID), new TypedArrayCodec());
    $client->getExtensionObjectRepository()->register(NodeId::numeric(2, TYPED_POINT_ID), new TypedPointCodec());

    return $client;
}

function typedReadResponse(Variant ...$values): string
{
    return buildMsgResponse(634, function (BinaryEncoder $e) use ($values) {
        $e->writeInt32(count($values));
        foreach ($values as $value) {
            $e->writeByte(0x01);
            $e->writeVariant($value);
        }
        $e->writeInt32(0);
    });
}

function typedWriteResponse(int $count = 1): string
{
    return buildMsgResponse(676, function (BinaryEncoder $e) use ($count) {
        $e->writeInt32($count);
        for ($i = 0; $i < $count; $i++) {
            $e->writeUInt32(0);
        }
        $e->writeInt32(0);
    });
}

/** The bytes of an ExtensionObject with the given body, as they must appear in a request. */
function typedWire(int $typeId, int ...$fields): string
{
    $encoder = new BinaryEncoder();
    $encoder->writeExtensionObject(new ExtensionObject(NodeId::numeric(2, $typeId), 1, pack('V*', ...$fields)));

    return $encoder->getBuffer();
}

describe('Enum values', function () {

    it('casts a value by the DataType of the node, and reads the DataType once', function () {
        $mock = new MockTransport();
        $mock->addResponse(typedReadResponse(new Variant(BuiltinType::Int32, 2)));
        $mock->addResponse(typedReadResponse(new Variant(BuiltinType::NodeId, NodeId::numeric(2, 3003))));
        $mock->addResponse(typedReadResponse(new Variant(BuiltinType::Int32, 1)));
        $client = setupConnectedClient($mock);
        setClientProperty($client, 'enumMappings', ['ns=2;i=3003' => TypedMode::class]);

        expect($client->read('ns=2;s=Mode')->getValue())->toBe(TypedMode::Automatic);
        expect($client->read('ns=2;s=Mode')->getValue())->toBe(TypedMode::Manual);
        expect($mock->sent)->toHaveCount(3);
    });

    it('leaves integers of other data types alone', function () {
        $mock = new MockTransport();
        $mock->addResponse(typedReadResponse(new Variant(BuiltinType::Int32, 2)));
        $mock->addResponse(typedReadResponse(new Variant(BuiltinType::NodeId, NodeId::numeric(0, 6))));
        $client = setupConnectedClient($mock);
        setClientProperty($client, 'enumMappings', ['ns=2;i=3003' => TypedMode::class]);

        expect($client->read('ns=2;s=Counter')->getValue())->toBe(2);
    });

    it('does not read the DataType when the value cannot be an enum', function () {
        $mock = new MockTransport();
        $mock->addResponse(typedReadResponse(new Variant(BuiltinType::UInt16, 2)));
        $mock->addResponse(typedReadResponse(new Variant(BuiltinType::Int32, 2)));
        $client = setupConnectedClient($mock);
        setClientProperty($client, 'enumMappings', ['ns=2;i=3003' => TypedMode::class]);

        expect($client->read('ns=2;s=Port')->getValue())->toBe(2);
        expect($client->read('ns=2;s=Mode', AttributeId::ValueRank)->getValue())->toBe(2);
        expect($mock->sent)->toHaveCount(2);
    });

    it('writes an enum as its value', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeVariant(new Variant(BuiltinType::Int32, [TypedMode::Manual, TypedMode::Automatic]));

        expect((new BinaryDecoder($encoder->getBuffer()))->readVariant()->value)->toBe([1, 2]);
    });
});

describe('Structures', function () {

    it('writes a DTO through its codec', function () {
        $mock = new MockTransport();
        $mock->addResponse(typedWriteResponse());

        typedClient($mock)->write('ns=2;s=Point', new TypedPoint(3, 4), BuiltinType::ExtensionObject);

        expect($mock->sent[0])->toContain(typedWire(TYPED_POINT_ID, 3, 4));
    });

    it('detects the type when it is not given', function () {
        $mock = new MockTransport();
        $current = new Variant(BuiltinType::ExtensionObject, new ExtensionObject(NodeId::numeric(2, TYPED_POINT_ID), 1, pack('V*', 0, 0)));
        $mock->addResponse(typedReadResponse($current));
        $mock->addResponse(typedWriteResponse());

        typedClient($mock)->write('ns=2;s=Point', new TypedPoint(3, 4));

        expect($mock->sent[1])->toContain(typedWire(TYPED_POINT_ID, 3, 4));
    });

    it('writes back the value it has read', function () {
        $mock = new MockTransport();
        $current = new Variant(BuiltinType::ExtensionObject, new ExtensionObject(NodeId::numeric(2, TYPED_POINT_ID), 1, pack('V*', 8, 9)));
        $mock->addResponse(typedReadResponse($current));
        $mock->addResponse(typedWriteResponse());
        $client = typedClient($mock);

        $client->write('ns=2;s=Point', $client->read('ns=2;s=Point')->getVariant()->value, BuiltinType::ExtensionObject);

        expect($mock->sent[1])->toContain(typedWire(TYPED_POINT_ID, 8, 9));
    });

    it('takes the type of a structure given as an array from the node', function () {
        $mock = new MockTransport();
        $current = new Variant(BuiltinType::ExtensionObject, new ExtensionObject(NodeId::numeric(2, TYPED_ARRAY_ID), 1, pack('V', 0)));
        $mock->addResponse(typedReadResponse($current));
        $mock->addResponse(typedWriteResponse());

        typedClient($mock)->write('ns=2;s=Array', ['v' => 6], BuiltinType::ExtensionObject);

        expect($mock->sent[1])->toContain(typedWire(TYPED_ARRAY_ID, 6));
    });

    it('writes a list of DTOs, also with writeMulti', function () {
        $mock = new MockTransport();
        $mock->addResponse(typedWriteResponse());

        typedClient($mock)->writeMulti([[
            'nodeId' => 'ns=2;s=Points',
            'value' => [new TypedPoint(1, 2), new TypedPoint(3, 4)],
            'type' => BuiltinType::ExtensionObject,
        ]]);

        expect($mock->sent[0])->toContain(typedWire(TYPED_POINT_ID, 1, 2) . typedWire(TYPED_POINT_ID, 3, 4));
    });

    it('passes a DTO to a method', function () {
        $mock = new MockTransport();
        $mock->addResponse(buildMsgResponse(715, function (BinaryEncoder $e) {
            $e->writeInt32(1);
            $e->writeUInt32(0);
            $e->writeInt32(0);
            $e->writeInt32(0);
            $e->writeInt32(1);
            $e->writeVariant(new Variant(BuiltinType::Null, null));
            $e->writeInt32(0);
        }));

        $result = typedClient($mock)->call('ns=2;s=O', 'ns=2;s=M', [new Variant(BuiltinType::ExtensionObject, new TypedPoint(5, 6))]);

        expect($mock->sent[0])->toContain(typedWire(TYPED_POINT_ID, 5, 6));
        expect($result->outputArguments[0]->value)->toBeNull();
    });

    it('refuses a structure whose type cannot be told, before sending anything', function (mixed $value) {
        $mock = new MockTransport();
        $client = typedClient($mock);

        expect(fn () => $client->call('ns=2;s=O', 'ns=2;s=M', [new Variant(BuiltinType::ExtensionObject, $value)]))
            ->toThrow(EncodingException::class, 'Cannot tell the ExtensionObject type');
        expect($mock->sent)->toBe([]);
    })->with([[new stdClass()], [['v' => 1]], [42]]);

    it('refuses an object of another class than the one the node holds', function () {
        $mock = new MockTransport();
        $current = new Variant(BuiltinType::ExtensionObject, new ExtensionObject(NodeId::numeric(2, TYPED_POINT_ID), 1, pack('V*', 0, 0)));
        $mock->addResponse(typedReadResponse($current));

        expect(fn () => typedClient($mock)->write('ns=2;s=Point', new stdClass(), BuiltinType::ExtensionObject))
            ->toThrow(EncodingException::class, 'Cannot tell the ExtensionObject type');
        expect($mock->sent)->toHaveCount(1);
    });

    it('refuses a decoded ExtensionObject without a codec instead of sending an empty body', function () {
        $object = new ExtensionObject(NodeId::numeric(2, 9999), 1, value: ['v' => 1]);

        expect(fn () => typedClient(new MockTransport())->write('ns=2;s=X', $object, BuiltinType::ExtensionObject))
            ->toThrow(EncodingException::class, 'No codec registered');
        expect(fn () => (new BinaryEncoder())->writeExtensionObject($object))
            ->toThrow(EncodingException::class, 'No codec registered');
    });

    it('encodes nested ExtensionObjects with the codecs of the repository', function () {
        $repository = new ExtensionObjectRepository();
        $repository->register(NodeId::numeric(2, TYPED_POINT_ID), new TypedPointCodec());
        $encoder = new BinaryEncoder($repository);
        $encoder->writeExtensionObject(new ExtensionObject(NodeId::numeric(2, TYPED_POINT_ID), 1, value: new TypedPoint(1, 2)));

        expect($encoder->getBuffer())->toBe(typedWire(TYPED_POINT_ID, 1, 2));
    });
});
