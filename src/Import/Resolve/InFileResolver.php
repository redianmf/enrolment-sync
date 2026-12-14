<?php

declare(strict_types=1);

namespace App\Import\Resolve;

use App\Import\Classify\Reason;
use App\Import\Csv\CsvRow;
use App\Import\Row\Validator;

/**
 * Resolves a file that disagrees with itself, before any comparison with
 * stored data.
 *
 * Precedence follows the spec: a row that fails validation takes no part at
 * all, then a person enrolled in one course with different roles makes every
 * one of those rows a conflict, and only then are repeats of the same
 * person-course-role resolved by file order. Duplicates resolve by first
 * occurrence, not by timestamp; the timestamp only decides whether the loser
 * is called a duplicate or a stale repeat.
 */
final class InFileResolver
{
    public function __construct(private readonly Validator $validator)
    {
    }

    /**
     * @param iterable<int, CsvRow> $rows
     */
    public function resolve(iterable $rows): ResolutionIndex
    {
        $roleMasks = [];
        $firstSeen = [];
        $repeats = [];

        foreach ($rows as $line => $csvRow) {
            $outcome = $this->validator->validate($csvRow->values);

            if (!$outcome->isAccepted()) {
                continue;
            }

            $row = $outcome->row;
            $key = ResolutionIndex::key($row->email, $row->courseCode);
            $bit = 1 << (int) array_search($row->role, Validator::ROLES, true);
            $roleMasks[$key] = ($roleMasks[$key] ?? 0) | $bit;

            // "line:timestamp" is deliberately a string: one small scalar per
            // unique person-course-role costs far less than a nested array.
            $seenKey = $key . "\0" . $bit;

            if (!isset($firstSeen[$seenKey])) {
                $firstSeen[$seenKey] = $line . ':' . $row->sourceUpdatedAt->getTimestamp();
                continue;
            }

            [$firstLine, $firstTimestamp] = explode(':', $firstSeen[$seenKey], 2);

            $repeats[$line] = [
                'reason' => $row->sourceUpdatedAt->getTimestamp() < (int) $firstTimestamp
                    ? Reason::StaleSource
                    : Reason::DuplicateInFile,
                'firstLine' => (int) $firstLine,
            ];
        }

        return new ResolutionIndex($roleMasks, $firstSeen, $repeats);
    }
}
