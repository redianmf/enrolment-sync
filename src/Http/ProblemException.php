<?php

declare(strict_types=1);

namespace App\Http;

use RuntimeException;

/**
 * A failure that already knows its HTTP status and stable machine-readable
 * code. Anything else is a server error with no internals exposed.
 */
final class ProblemException extends RuntimeException
{
    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly string $title,
        string $detail,
        public readonly array $extra = [],
    ) {
        parent::__construct($detail);
    }
}
