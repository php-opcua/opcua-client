<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Kernel;

/**
 * Operations whose retry limit can differ from the global one.
 *
 * A module passes a case to {@see ClientKernelInterface::executeWithRetry()} to say
 * what the request does; the kernel picks the limit.
 *
 * @see \PhpOpcua\Client\ClientBuilderInterface::setOperationRetries()
 */
enum RetryOperation: string
{
    case Read = 'read';
    case Write = 'write';
    case Call = 'call';
}
