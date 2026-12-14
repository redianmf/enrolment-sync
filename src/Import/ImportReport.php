<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Classify\Action;
use App\Import\Classify\Reason;

/**
 * Everything an operator needs to understand one import run.
 *
 * Rejections, skips and conflicts are counted separately because they fail for
 * different reasons: a rejection is bad input, a skip is a row that lost to
 * another row, and a conflict is data that contradicts itself. Warnings are
 * kept apart too: a warning means the row was stored but something about it
 * deserves a human's attention.
 */
final class ImportReport
{
    public int $rows = 0;

    public int $written = 0;

    public int $created = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    public int $deleted = 0;

    /** @var list<array{line: int, action: Action, reason: Reason, detail: string}> */
    public array $rejects = [];

    /** @var list<array{line: int, action: Action, reason: Reason, detail: string}> */
    public array $skips = [];

    /** @var list<array{line: int, action: Action, reason: Reason, detail: string}> */
    public array $conflicts = [];

    /** @var list<array{line: int, detail: string}> */
    public array $warnings = [];

    public function reject(int $line, Reason $reason, string $detail): void
    {
        $this->rejects[] = [
            'line' => $line,
            'action' => Action::Skip,
            'reason' => $reason,
            'detail' => $detail,
        ];
    }

    public function skip(int $line, Reason $reason, string $detail): void
    {
        $this->skips[] = [
            'line' => $line,
            'action' => Action::Skip,
            'reason' => $reason,
            'detail' => $detail,
        ];
    }

    public function conflict(int $line, string $detail): void
    {
        $this->conflicts[] = [
            'line' => $line,
            'action' => Action::Conflict,
            'reason' => Reason::RoleConflictInFile,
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

    public function skipped(): int
    {
        return count($this->skips);
    }

    public function conflicted(): int
    {
        return count($this->conflicts);
    }

    public function warned(): int
    {
        return count($this->warnings);
    }
}
