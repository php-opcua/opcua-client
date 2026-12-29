<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Module;

use PhpOpcua\Client\Exception\ProtocolException;

/**
 * Stops following continuation points when a server never ends the sequence.
 *
 * A repeated continuation point is not an error: servers may reuse the same value for every page.
 */
final class ContinuationLimit
{
    public const MAX_PAGES = 10000;

    public const MAX_EMPTY_PAGES = 100;

    private int $pages = 0;

    private int $emptyPages = 0;

    /**
     * @param int $maxPages Pages accepted in total. 0 means no limit.
     * @param int $maxEmptyPages Empty pages in a row that stop the sequence. 0 means no limit.
     */
    public function __construct(
        private readonly int $maxPages = self::MAX_PAGES,
        private readonly int $maxEmptyPages = self::MAX_EMPTY_PAGES,
    ) {
    }

    /**
     * Count a page that is followed by a continuation point.
     *
     * @param int $results Number of results in the page.
     * @return void
     *
     * @throws ProtocolException If the server returned too many pages, or too many empty pages in a row.
     */
    public function addPage(int $results): void
    {
        $this->pages++;
        $this->emptyPages = $results === 0 ? $this->emptyPages + 1 : 0;

        if ($this->maxEmptyPages > 0 && $this->emptyPages >= $this->maxEmptyPages) {
            throw new ProtocolException(sprintf('The server returned %d empty pages in a row without ending the sequence', $this->emptyPages));
        }

        if ($this->maxPages > 0 && $this->pages > $this->maxPages) {
            throw new ProtocolException(sprintf('The server returned more than %d pages without ending the sequence', $this->maxPages));
        }
    }
}
