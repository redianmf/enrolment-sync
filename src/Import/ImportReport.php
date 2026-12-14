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

    /**
     * One entry per data row, keyed by 1-based data line. Parallel arrays keep
     * a 200,000-row report well inside the memory limit.
     *
     * @var array<int, Action>
     */
    public array $actions = [];

    /** @var array<int, Reason> */
    public array $reasons = [];

    public function classify(int $line, Action $action, Reason $reason): void
    {
        $this->actions[$line] = $action;
        $this->reasons[$line] = $reason;
    }

    /**
     * @return list<array{line: int, action: Action, reason: Reason}>
     */
    public function classifications(): array
    {
        ksort($this->actions);
        $classifications = [];

        foreach ($this->actions as $line => $action) {
            $classifications[] = [
                'line' => $line,
                'action' => $action,
                'reason' => $this->reasons[$line],
            ];
        }

        return $classifications;
    }

    public function reject(int $line, Reason $reason, string $detail): void
    {
        $this->classify($line, Action::Skip, $reason);

        $this->rejects[] = [
            'line' => $line,
            'action' => Action::Skip,
            'reason' => $reason,
            'detail' => $detail,
        ];
    }

    public function skip(int $line, Reason $reason, string $detail): void
    {
        $this->classify($line, Action::Skip, $reason);

        $this->skips[] = [
            'line' => $line,
            'action' => Action::Skip,
            'reason' => $reason,
            'detail' => $detail,
        ];
    }

    public function conflict(int $line, string $detail): void
    {
        $this->classify($line, Action::Conflict, Reason::RoleConflictInFile);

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

    /**
     * The shared preview/apply summary. `skip` includes validation rejects.
     *
     * @return array{
     *     rows: int,
     *     actions: array{create: int, update: int, unchanged: int, skip: int, conflict: int},
     *     rejected: int,
     *     warnings: int,
     *     deleted: int
     * }
     */
    public function summary(): array
    {
        return [
            'rows' => $this->rows,
            'actions' => $this->actionCounts(),
            'rejected' => $this->rejected(),
            'warnings' => $this->warned(),
            'deleted' => $this->deleted,
        ];
    }

    /**
     * One count per action, including validation rejects in `skip`.
     *
     * @return array{create: int, update: int, unchanged: int, skip: int, conflict: int}
     */
    public function actionCounts(): array
    {
        $counts = [
            'create' => 0,
            'update' => 0,
            'unchanged' => 0,
            'skip' => 0,
            'conflict' => 0,
        ];

        foreach ($this->actions as $action) {
            $counts[$action->value]++;
        }

        return $counts;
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
