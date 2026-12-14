<?php

declare(strict_types=1);

namespace App\Import\Csv;

/**
 * One CSV record, in both shapes the import path needs.
 *
 * `values` is the canonical, trimmed field map the validator understands.
 * `raw` is the record exactly as it appeared in the source, aligned to the
 * header order, so the rejects download can return the exporter's own columns
 * rather than a reshaped copy.
 */
final readonly class CsvRow
{
    /**
     * @param array<string, string> $values canonical column name => trimmed value
     * @param list<string> $raw source field values in header order
     */
    public function __construct(
        public array $values,
        public array $raw,
    ) {
    }
}
