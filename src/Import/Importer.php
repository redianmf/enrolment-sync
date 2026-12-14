<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Classify\Action;
use App\Import\Classify\Reason;
use App\Import\Csv\Reader;
use App\Import\Repository\EnrolmentRepository;
use App\Import\Resolve\InFileResolver;
use App\Import\Row\EnrolmentRow;
use App\Import\Row\StoredEnrolment;
use App\Import\Row\Validator;
use App\Import\Transaction\ImportTransaction;

/**
 * The only place that classifies and writes enrolments.
 *
 * Precedence follows the spec: the whole file is indexed first so role
 * conflicts and repeats are resolved before storage is consulted; surviving
 * rows are then compared with stored state in bounded batches. Only creates
 * and updates may reach storage — unchanged rows never issue SQL — and after
 * the writes, stored enrolments whose person-course is named nowhere in the
 * file are removed.
 *
 * An apply runs all of that inside one transaction and one advisory lock. A
 * dry run performs the same classification and counts deletions without
 * acquiring the lock or writing anything.
 */
final class Importer
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly Reader $reader,
        private readonly Validator $validator,
        private readonly InFileResolver $resolver,
        private readonly EnrolmentRepository $repository,
        private readonly ImportTransaction $transaction,
    ) {
    }

    public function import(string $path, bool $dryRun = false): ImportReport
    {
        if ($dryRun) {
            return $this->classify($path, true);
        }

        return $this->transaction->run(fn (): ImportReport => $this->classify($path, false));
    }

    private function classify(string $path, bool $dryRun): ImportReport
    {
        $report = new ImportReport();
        $resolution = $this->resolver->resolve($this->reader->read($path));
        $batch = [];
        $protectedKeys = [];

        foreach ($this->reader->read($path) as $line => $rawRow) {
            $report->rows++;

            // Protect before validation: a row that cannot be applied must
            // still never authorise deleting the enrolment it names.
            $key = $this->validator->personCourseKey($rawRow);

            if ($key !== null) {
                $protectedKeys[$key] = true;
            }

            $outcome = $this->validator->validate($rawRow);

            if (!$outcome->isAccepted()) {
                $report->reject($line, $outcome->reason, $outcome->detail);
                continue;
            }

            $row = $outcome->row;

            if ($resolution->hasRoleConflict($row->email, $row->courseCode)) {
                $report->conflict($line, sprintf(
                    'roles %s disagree for this person and course',
                    implode(' and ', $resolution->rolesFor($row->email, $row->courseCode)),
                ));
                continue;
            }

            $repeat = $resolution->repeat($line);

            if ($repeat !== null) {
                $report->skip($line, $repeat['reason'], $this->repeatDetail($repeat));

                continue;
            }

            $batch[] = [
                'line' => $line,
                'row' => $row,
                'warning' => $outcome->warning,
            ];

            if (count($batch) >= self::BATCH_SIZE) {
                $this->classifyBatch($batch, $report, $dryRun);
                $batch = [];
            }
        }

        $this->classifyBatch($batch, $report, $dryRun);

        $report->deleted = $dryRun
            ? $this->repository->countAbsent($protectedKeys)
            : $this->repository->deleteAbsent($protectedKeys);

        return $report;
    }

    /**
     * @param list<array{line: int, row: EnrolmentRow, warning: ?string}> $batch
     */
    private function classifyBatch(array $batch, ImportReport $report, bool $dryRun): void
    {
        if ($batch === []) {
            return;
        }

        $keys = array_map(
            static fn (array $item): array => [
                'email' => $item['row']->email,
                'course_code' => $item['row']->courseCode,
            ],
            $batch,
        );

        $stored = $this->repository->findByKeys($keys);

        foreach ($batch as $item) {
            $row = $item['row'];
            $existing = $stored[StoredEnrolment::key($row->email, $row->courseCode)] ?? null;

            if ($existing === null) {
                $report->created++;
                $report->classify($item['line'], Action::Create, Reason::Ok);

                if (!$dryRun && $this->repository->create($row)) {
                    $report->written++;
                }

                $this->warn($report, $item);

                continue;
            }

            if ($existing->matches($row)) {
                $report->unchanged++;
                $report->classify($item['line'], Action::Unchanged, Reason::Ok);
                $this->warn($report, $item);

                continue;
            }

            if ($row->sourceUpdatedAt->getTimestamp() >= $existing->sourceUpdatedAt) {
                $report->updated++;
                $report->classify($item['line'], Action::Update, Reason::Ok);

                if (!$dryRun && $this->repository->update($row)) {
                    $report->written++;
                }

                $this->warn($report, $item);

                continue;
            }

            $report->skip($item['line'], Reason::StaleSource, sprintf(
                'source_updated_at %s is older than stored %s',
                $this->utc($row->sourceUpdatedAt->getTimestamp()),
                $this->utc($existing->sourceUpdatedAt),
            ));
        }
    }

    /**
     * @param array{line: int, row: EnrolmentRow, warning: ?string} $item
     */
    private function warn(ImportReport $report, array $item): void
    {
        if ($item['warning'] !== null) {
            $report->warn($item['line'], $item['warning']);
        }
    }

    /**
     * @param array{reason: Reason, firstLine: int} $repeat
     */
    private function repeatDetail(array $repeat): string
    {
        if ($repeat['reason'] === Reason::StaleSource) {
            return sprintf('source_updated_at is older than line %d', $repeat['firstLine']);
        }

        return sprintf('duplicate of line %d', $repeat['firstLine']);
    }

    private function utc(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
