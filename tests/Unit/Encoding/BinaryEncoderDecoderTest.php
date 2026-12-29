<?php

declare(strict_types=1);

use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Exception\EncodingException;
use PhpOpcua\Client\Types\LocalizedText;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\QualifiedName;

describe('BinaryEncoder/Decoder round-trip', function () {

    it('encodes and decodes Boolean', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeBoolean(true);
        $encoder->writeBoolean(false);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readBoolean())->toBeTrue();
        expect($decoder->readBoolean())->toBeFalse();
    });

    it('encodes and decodes Byte', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeByte(0);
        $encoder->writeByte(255);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readByte())->toBe(0);
        expect($decoder->readByte())->toBe(255);
    });

    it('encodes and decodes SByte', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeSByte(-128);
        $encoder->writeSByte(127);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readSByte())->toBe(-128);
        expect($decoder->readSByte())->toBe(127);
    });

    it('encodes and decodes UInt16', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeUInt16(0);
        $encoder->writeUInt16(65535);
        $encoder->writeUInt16(1234);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readUInt16())->toBe(0);
        expect($decoder->readUInt16())->toBe(65535);
        expect($decoder->readUInt16())->toBe(1234);
    });

    it('encodes and decodes Int16', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeInt16(-32768);
        $encoder->writeInt16(32767);
        $encoder->writeInt16(0);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readInt16())->toBe(-32768);
        expect($decoder->readInt16())->toBe(32767);
        expect($decoder->readInt16())->toBe(0);
    });

    it('encodes and decodes UInt32', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeUInt32(0);
        $encoder->writeUInt32(4294967295);
        $encoder->writeUInt32(42);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readUInt32())->toBe(0);
        expect($decoder->readUInt32())->toBe(4294967295);
        expect($decoder->readUInt32())->toBe(42);
    });

    it('encodes and decodes Int32', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeInt32(-1);
        $encoder->writeInt32(0);
        $encoder->writeInt32(2147483647);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readInt32())->toBe(-1);
        expect($decoder->readInt32())->toBe(0);
        expect($decoder->readInt32())->toBe(2147483647);
    });

    it('encodes and decodes Int64', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeInt64(0);
        $encoder->writeInt64(-1);
        $encoder->writeInt64(123456789012345);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readInt64())->toBe(0);
        expect($decoder->readInt64())->toBe(-1);
        expect($decoder->readInt64())->toBe(123456789012345);
    });

    it('encodes and decodes Float', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeFloat(3.14);
        $encoder->writeFloat(0.0);
        $encoder->writeFloat(-1.5);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readFloat())->toBeFloat()->toEqualWithDelta(3.14, 0.001);
        expect($decoder->readFloat())->toBe(0.0);
        expect($decoder->readFloat())->toBe(-1.5);
    });

    it('encodes and decodes Double', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeDouble(3.141592653589793);
        $encoder->writeDouble(0.0);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readDouble())->toBe(3.141592653589793);
        expect($decoder->readDouble())->toBe(0.0);
    });

    it('encodes and decodes String', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeString('Hello, OPC UA!');
        $encoder->writeString('');
        $encoder->writeString(null);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readString())->toBe('Hello, OPC UA!');
        expect($decoder->readString())->toBe('');
        expect($decoder->readString())->toBeNull();
    });

    it('encodes and decodes ByteString', function () {
        $encoder = new BinaryEncoder();
        $bytes = "\x00\x01\x02\xFF";
        $encoder->writeByteString($bytes);
        $encoder->writeByteString(null);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        expect($decoder->readByteString())->toBe($bytes);
        expect($decoder->readByteString())->toBeNull();
    });

    it('preserves adjacent microseconds and fractional dates before 1970', function () {
        $encoder = new BinaryEncoder();
        $dates = ['2026-01-01 10:00:00.000000', '2026-01-01 10:00:00.000001', '1969-12-31 23:59:59.500000'];
        foreach ($dates as $date) {
            $encoder->writeDateTime(new DateTimeImmutable($date . ' UTC'));
        }

        expect($encoder->getBuffer())->toBe(pack('P*', 134117352000000000, 134117352000000010, 116444735995000000));
        $decoder = new BinaryDecoder($encoder->getBuffer());
        foreach ($dates as $date) {
            expect($decoder->readDateTime()?->format('Y-m-d H:i:s.u'))->toBe($date);
        }
    });

    it('gives 1000 consecutive microseconds distinct encodings and exact round trips', function () {
        $start = new DateTimeImmutable('2026-01-01 10:00:00 UTC');
        $encodings = [];
        for ($i = 0; $i < 1000; $i++) {
            $date = $start->modify("+{$i} microseconds");
            $encoder = new BinaryEncoder();
            $encoder->writeDateTime($date);
            $encodings[$encoder->getBuffer()] = true;

            expect((new BinaryDecoder($encoder->getBuffer()))->readDateTime() == $date)->toBeTrue();
        }

        expect($encodings)->toHaveCount(1000);
    });

    it('encodes DateTime boundary values', function (string $date, int $ticks, ?string $decoded) {
        $encoder = new BinaryEncoder();
        $encoder->writeDateTime(new DateTimeImmutable($date));

        expect($encoder->getBuffer())->toBe(pack('P', $ticks));
        expect((new BinaryDecoder($encoder->getBuffer()))->readDateTime()?->format('Y-m-d H:i:s.u'))->toBe($decoded);
    })->with([
        'before 1601' => ['1600-12-31 23:59:59.999999 UTC', 0, null],
        'year 1' => ['0001-01-01 00:00:00 UTC', 0, null],
        'start of 1601' => ['1601-01-01 00:00:00 UTC', 0, null],
        'first representable microsecond' => ['1601-01-01 00:00:00.000001 UTC', 10, '1601-01-01 00:00:00.000001'],
        'microsecond before the Unix epoch' => ['1969-12-31 23:59:59.999999 UTC', 116444735999999990, '1969-12-31 23:59:59.999999'],
        'Unix epoch' => ['1970-01-01 00:00:00 UTC', 116444736000000000, '1970-01-01 00:00:00.000000'],
        'non-UTC time zone' => ['2026-07-01 12:00:00.999999 Europe/Rome', 134273736009999990, '2026-07-01 10:00:00.999999'],
        'last microsecond of 9999' => ['9999-12-31 23:59:59.999999 UTC', 2650467743999999990, '9999-12-31 23:59:59.999999'],
    ]);

    it('encodes dates after the year 9999 as the maximum Int64', function (int $year) {
        $encoder = new BinaryEncoder();
        $encoder->writeDateTime((new DateTimeImmutable('2026-01-01 00:00:00 UTC'))->setDate($year, 1, 1));

        expect($encoder->getBuffer())->toBe(pack('P', PHP_INT_MAX));
    })->with([10000, 40000]);

    it('keeps the maximum Int64 DateTime unchanged when decoded and encoded again', function () {
        $encoder = new BinaryEncoder();
        $encoder->writeDateTime((new BinaryDecoder(pack('P', PHP_INT_MAX)))->readDateTime());

        expect($encoder->getBuffer())->toBe(pack('P', PHP_INT_MAX));
    });

    it('drops sub-microsecond ticks without rounding', function (int $ticks, ?string $expected) {
        expect((new BinaryDecoder(pack('P', $ticks)))->readDateTime()?->format('Y-m-d H:i:s.u'))->toBe($expected);
    })->with([
        [134117352001234569, '2026-01-01 10:00:00.123456'],
        [116444735999999999, '1969-12-31 23:59:59.999999'],
        [2650467743999999999, '9999-12-31 23:59:59.999999'],
    ]);

    it('encodes and decodes DateTime', function () {
        $encoder = new BinaryEncoder();
        $date = new DateTimeImmutable('2024-01-15T10:30:00Z');
        $encoder->writeDateTime($date);
        $encoder->writeDateTime(null);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        $decoded = $decoder->readDateTime();
        expect($decoded)->not->toBeNull();
        expect($decoded->format('Y-m-d H:i:s'))->toBe('2024-01-15 10:30:00');
        expect($decoder->readDateTime())->toBeNull();
    });

    it('encodes and decodes NodeId TwoByte', function () {
        $nodeId = NodeId::numeric(0, 42);

        $encoder = new BinaryEncoder();
        $encoder->writeNodeId($nodeId);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        $decoded = $decoder->readNodeId();

        expect($decoded->getNamespaceIndex())->toBe(0);
        expect($decoded->getIdentifier())->toBe(42);
        expect($encoder->getSize())->toBe(2); // TwoByte encoding
    });

    it('encodes and decodes NodeId FourByte', function () {
        $nodeId = NodeId::numeric(1, 1000);

        $encoder = new BinaryEncoder();
        $encoder->writeNodeId($nodeId);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        $decoded = $decoder->readNodeId();

        expect($decoded->getNamespaceIndex())->toBe(1);
        expect($decoded->getIdentifier())->toBe(1000);
        expect($encoder->getSize())->toBe(4); // FourByte encoding
    });

    it('encodes and decodes NodeId Numeric (large)', function () {
        $nodeId = NodeId::numeric(256, 100000);

        $encoder = new BinaryEncoder();
        $encoder->writeNodeId($nodeId);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        $decoded = $decoder->readNodeId();

        expect($decoded->getNamespaceIndex())->toBe(256);
        expect($decoded->getIdentifier())->toBe(100000);
    });

    it('encodes and decodes NodeId String', function () {
        $nodeId = NodeId::string(2, 'MyVariable');

        $encoder = new BinaryEncoder();
        $encoder->writeNodeId($nodeId);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        $decoded = $decoder->readNodeId();

        expect($decoded->getNamespaceIndex())->toBe(2);
        expect($decoded->getIdentifier())->toBe('MyVariable');
        expect($decoded->isString())->toBeTrue();
    });

    it('encodes and decodes QualifiedName', function () {
        $name = new QualifiedName(1, 'Temperature');

        $encoder = new BinaryEncoder();
        $encoder->writeQualifiedName($name);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        $decoded = $decoder->readQualifiedName();

        expect($decoded->getNamespaceIndex())->toBe(1);
        expect($decoded->getName())->toBe('Temperature');
    });

    it('encodes and decodes LocalizedText', function () {
        $text = new LocalizedText('en', 'Hello World');

        $encoder = new BinaryEncoder();
        $encoder->writeLocalizedText($text);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        $decoded = $decoder->readLocalizedText();

        expect($decoded->getLocale())->toBe('en');
        expect($decoded->getText())->toBe('Hello World');
    });

    it('encodes and decodes LocalizedText with no locale', function () {
        $text = new LocalizedText(null, 'No locale');

        $encoder = new BinaryEncoder();
        $encoder->writeLocalizedText($text);

        $decoder = new BinaryDecoder($encoder->getBuffer());
        $decoded = $decoder->readLocalizedText();

        expect($decoded->getLocale())->toBeNull();
        expect($decoded->getText())->toBe('No locale');
    });

    it('throws on buffer underflow', function () {
        $decoder = new BinaryDecoder('');
        $decoder->readByte();
    })->throws(EncodingException::class);
});
