<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Event;

use PhpOpcua\Client\OpcUaClientInterface;
use PhpOpcua\Client\Types\NodeId;

/**
 * Dispatched when a cache lookup does not find a cached result.
 *
 * @see \PhpOpcua\Client\Client\ManagesCacheRuntimeTrait::cachedFetch()
 */
readonly class CacheMiss
{
    /**
     * @param OpcUaClientInterface $client
     * @param string $key The cache key.
     * @param ?string $operation What the entry holds, e.g. `browse` or `resolve`. Null for keys not built by the client.
     * @param ?NodeId $nodeId The node the entry belongs to. Null for endpoint-wide entries.
     */
    public function __construct(
        public OpcUaClientInterface $client,
        public string $key,
        public ?string $operation = null,
        public ?NodeId $nodeId = null,
    ) {
    }
}
