<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Receives every classified row in file order, exactly once.
 *
 * Importers that only need summary counts pass no observer. The HTTP preview
 * passes one that streams each row to disk, which is how a 200,000-row preview
 * stays inside the memory ceiling.
 */
interface ImportObserver
{
    public function row(ClassifiedRow $row): void;
}
