<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Kernel;

use Closure;

/**
 * Optional retry policy for the ReadWrite module.
 */
interface OperationRetryKernelInterface extends ClientKernelInterface
{
    /**
     * @template T
     * @param 'read'|'write'|'call' $service
     * @param Closure(): T $operation
     * @return T
     */
    public function executeWithOperationRetry(string $service, Closure $operation): mixed;
}
