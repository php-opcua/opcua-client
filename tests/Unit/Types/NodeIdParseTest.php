<?php

declare(strict_types=1);

use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Exception\InvalidNodeIdException;
use PhpOpcua\Client\Types\NodeId;

describe('NodeId::parse', function () {

    it('rejects invalid numeric fields instead of selecting another node', function (string $input) {
        expect(fn () => NodeId::parse($input))->toThrow(InvalidNodeIdException::class);
    })->with(['ns=abc;i=23', 'ns=;i=23', 'ns=-1;s=text', 'ns=65536;i=1', 'i=', 'i=-1', 'i=47B', 'i=1e2', 'i=4294967296']);

    it('rejects numeric fields larger than a PHP integer', function (string $input) {
        expect(fn () => NodeId::parse($input))->toThrow(InvalidNodeIdException::class);
    })->with(['i=99999999999999999999', 'ns=99999999999999999999;i=1']);

    it('rejects numeric fields with whitespace, signs or non-decimal notation', function (string $input) {
        expect(fn () => NodeId::parse($input))->toThrow(InvalidNodeIdException::class);
    })->with(['i=47 ', 'i= 47', "i=47\n", 'i=+47', 'i=0x2F', 'i=47.0', 'ns= 2;i=47', "ns=2\n;i=47", 'ns=+2;i=47']);

    it('rejects a malformed numeric NodeId in a wire payload', function (string $input) {
        expect(fn () => NodeId::fromWireArray(['v' => $input]))->toThrow(InvalidNodeIdException::class);
    })->with(['ns=2;i=47B', 'ns=65537;i=47', 'ns=2;i=4294967297']);

    it('keeps boundary values unchanged through the binary codec', function (string $input) {
        $encoder = new BinaryEncoder();
        $encoder->writeNodeId(NodeId::parse($input));

        expect((string) (new BinaryDecoder($encoder->getBuffer()))->readNodeId())->toBe($input);
    })->with([
        'i=255',
        'i=256',
        'ns=255;i=65535',
        'ns=256;i=65535',
        'ns=255;i=65536',
        'ns=65535;i=4294967295',
        'ns=65535;s=47B',
    ]);

    it('checks numeric ranges for directly constructed nodes', function () {
        expect(fn () => NodeId::numeric(0, -1))->toThrow(InvalidNodeIdException::class);
        expect(fn () => NodeId::string(65536, 'tag'))->toThrow(InvalidNodeIdException::class);
        expect(fn () => new NodeId(2, '47B'))->toThrow(InvalidNodeIdException::class);
    });

    it('preserves valid boundary values and string identifiers', function () {
        expect((string) NodeId::parse('ns=65535;i=4294967295'))->toBe('ns=65535;i=4294967295');
        expect((string) NodeId::parse('ns=02;i=000'))->toBe('ns=2;i=0');
        expect((string) NodeId::parse('ns=2;s=47B'))->toBe('ns=2;s=47B');
    });

    it('parses a numeric NodeId without namespace', function () {
        $nodeId = NodeId::parse('i=85');

        expect($nodeId->getNamespaceIndex())->toBe(0);
        expect($nodeId->getIdentifier())->toBe(85);
        expect($nodeId->isNumeric())->toBeTrue();
    });

    it('parses a numeric NodeId with namespace 0', function () {
        $nodeId = NodeId::parse('ns=0;i=2253');

        expect($nodeId->getNamespaceIndex())->toBe(0);
        expect($nodeId->getIdentifier())->toBe(2253);
        expect($nodeId->isNumeric())->toBeTrue();
    });

    it('parses a numeric NodeId with namespace 2', function () {
        $nodeId = NodeId::parse('ns=2;i=1001');

        expect($nodeId->getNamespaceIndex())->toBe(2);
        expect($nodeId->getIdentifier())->toBe(1001);
        expect($nodeId->isNumeric())->toBeTrue();
    });

    it('parses a string NodeId', function () {
        $nodeId = NodeId::parse('ns=2;s=MyNode');

        expect($nodeId->getNamespaceIndex())->toBe(2);
        expect($nodeId->getIdentifier())->toBe('MyNode');
        expect($nodeId->isString())->toBeTrue();
    });

    it('parses a string NodeId with special characters', function () {
        $nodeId = NodeId::parse('ns=1;s=My.Node/With=Chars');

        expect($nodeId->getNamespaceIndex())->toBe(1);
        expect($nodeId->getIdentifier())->toBe('My.Node/With=Chars');
        expect($nodeId->isString())->toBeTrue();
    });

    it('parses a guid NodeId', function () {
        $guid = '72962B91-FA75-4AE6-8D28-B404DC7DAF63';
        $nodeId = NodeId::parse("ns=0;g={$guid}");

        expect($nodeId->getNamespaceIndex())->toBe(0);
        expect($nodeId->getIdentifier())->toBe($guid);
        expect($nodeId->isGuid())->toBeTrue();
    });

    it('parses an opaque NodeId', function () {
        $nodeId = NodeId::parse('ns=0;b=AQID');

        expect($nodeId->getNamespaceIndex())->toBe(0);
        expect($nodeId->getIdentifier())->toBe('AQID');
        expect($nodeId->isOpaque())->toBeTrue();
    });

    it('throws on missing identifier type', function () {
        NodeId::parse('ns=2');
    })->throws(InvalidNodeIdException::class);

    it('throws on unknown type character', function () {
        NodeId::parse('ns=2;x=123');
    })->throws(InvalidNodeIdException::class, 'Unknown NodeId type identifier: x');

    it('throws on completely invalid format', function () {
        NodeId::parse('garbage');
    })->throws(InvalidNodeIdException::class);
});

describe('NodeId::toString', function () {

    it('serializes numeric NodeId without namespace prefix when ns=0', function () {
        $nodeId = NodeId::numeric(0, 85);

        expect($nodeId->toString())->toBe('i=85');
        expect((string) $nodeId)->toBe('i=85');
    });

    it('serializes numeric NodeId with namespace prefix when ns>0', function () {
        $nodeId = NodeId::numeric(2, 1001);

        expect($nodeId->toString())->toBe('ns=2;i=1001');
    });

    it('serializes string NodeId', function () {
        $nodeId = NodeId::string(2, 'MyNode');

        expect($nodeId->toString())->toBe('ns=2;s=MyNode');
    });

    it('serializes guid NodeId', function () {
        $guid = '72962B91-FA75-4AE6-8D28-B404DC7DAF63';
        $nodeId = NodeId::guid(0, $guid);

        expect($nodeId->toString())->toBe("g={$guid}");
    });

    it('serializes opaque NodeId', function () {
        $nodeId = NodeId::opaque(1, 'AQID');

        expect($nodeId->toString())->toBe('ns=1;b=AQID');
    });
});

describe('NodeId parse/toString roundtrip', function () {

    it('roundtrips numeric NodeId', function () {
        $original = 'ns=2;i=1001';
        expect(NodeId::parse($original)->toString())->toBe($original);
    });

    it('roundtrips string NodeId', function () {
        $original = 'ns=3;s=My.Variable';
        expect(NodeId::parse($original)->toString())->toBe($original);
    });

    it('roundtrips numeric NodeId without namespace', function () {
        $original = 'i=85';
        expect(NodeId::parse($original)->toString())->toBe($original);
    });

    it('roundtrips guid NodeId', function () {
        $original = 'ns=0;g=72962B91-FA75-4AE6-8D28-B404DC7DAF63';
        // ns=0 is omitted in output
        expect(NodeId::parse($original)->toString())->toBe('g=72962B91-FA75-4AE6-8D28-B404DC7DAF63');
    });
});
