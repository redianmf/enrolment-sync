<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Csv\CsvRow;

/**
 * One fully classified data row.
 *
 * The CLI turns this into report counts, HTTP writes it to the preview cache,
 * and a future surface can render it directly. It exists so that the import
 * core can emit its decisions without knowing which adapter is listening.
 */
final readonly class ClassifiedRow
{
    public function __construct(
        public int $line,
        public Classify\Action $action,
        public Classify\Reason $reason,
        public string $detail,
        public ?string $warning,
        public CsvRow $source,
    ) {
    }
}
