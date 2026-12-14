<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Classify\Reason;

/**
 * Everything an operator needs to understand one import run.
 *
 * Rejections and warnings are kept apart on purpose: a rejection means the row
 * was not stored, while a warning means the row was stored but something about
 * it deserves a human's attention.
 */
final class ImportReport
{
    public int $rows = 0;

    public int $written = 0;

    /** @var list<array{line: int, reason: Reason, detail: string}> */
    public array $rejects = [];

    /** @var list<array{line: int, detail: string}> */
    public array $warnings = [];

    public function reject(int $line, Reason $reason, string $detail): void
    {
        $this->rejects[] = [
            'line' => $line,
            'reason' => $reason,
            'detail' => $detail,
        ];
    }

    public function warn(int $line, string $detail): void
    {
        $this->warnings[] = [
            'line' => $line,
            'detail' => $detail,
        ];
    }

    public function rejected(): int
    {
        return count($this->rejects);
    }

    public function warned(): int
    {
        return count($this->warnings);
    }
}
