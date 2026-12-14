<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Classify\Action;
use App\Import\Classify\Reason;
use App\Import\Csv\CsvRow;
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
 *
 * Every decided row is also offered to an optional observer, in file order.
 * Decisions that need no database lookup wait in the same bounded buffer as
 * the rows that do, so observation order never depends on batch boundaries.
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

    public function import(string $path, bool $dryRun = false, ?ImportObserver $observer = null): ImportReport
    {
        if ($dryRun) {
            return $this->classify($path, true, $observer);
        }

        return $this->transaction->run(fn (): ImportReport => $this->classify($path, false, $observer));
    }

    private function classify(string $path, bool $dryRun, ?ImportObserver $observer): ImportReport
    {
        $report = new ImportReport();
        $resolution = $this->resolver->resolve($this->reader->read($path));
        $pending = [];
        $protectedKeys = [];

        foreach ($this->reader->read($path) as $line => $csvRow) {
            $report->rows++;
            $rawRow = $csvRow->values;

            // Protect before validation: a row that cannot be applied must
            // still never authorise deleting the enrolment it names.
            $key = $this->validator->personCourseKey($rawRow);

            if ($key !== null) {
                $protectedKeys[$key] = true;
            }

            $outcome = $this->validator->validate($rawRow);

            if (!$outcome->isAccepted()) {
                $report->reject($line, $outcome->reason, $outcome->detail);
                $pending[] = [
                    'line' => $line,
                    'source' => $csvRow,
                    'row' => null,
                    'action' => Action::Skip,
                    'reason' => $outcome->reason,
                    'detail' => $outcome->detail,
                ];
                $pending = $this->flushIfFull($pending, $report, $dryRun, $observer);

                continue;
            }

            $row = $outcome->row;

            if ($resolution->hasRoleConflict($row->email, $row->courseCode)) {
                $detail = sprintf(
                    'roles %s disagree for this person and course',
                    implode(' and ', $resolution->rolesFor($row->email, $row->courseCode)),
                );
                $report->conflict($line, $detail);
                $pending[] = [
                    'line' => $line,
                    'source' => $csvRow,
                    'row' => null,
                    'action' => Action::Conflict,
                    'reason' => Reason::RoleConflictInFile,
                    'detail' => $detail,
                ];
                $pending = $this->flushIfFull($pending, $report, $dryRun, $observer);

                continue;
            }

            $repeat = $resolution->repeat($line);

            if ($repeat !== null) {
                $detail = $this->repeatDetail($repeat);
                $report->skip($line, $repeat['reason'], $detail);
                $pending[] = [
                    'line' => $line,
                    'source' => $csvRow,
                    'row' => null,
                    'action' => Action::Skip,
                    'reason' => $repeat['reason'],
                    'detail' => $detail,
                ];
                $pending = $this->flushIfFull($pending, $report, $dryRun, $observer);

                continue;
            }

            $pending[] = [
                'line' => $line,
                'source' => $csvRow,
                'row' => $row,
                'warning' => $outcome->warning,
            ];

            $pending = $this->flushIfFull($pending, $report, $dryRun, $observer);
        }

        $this->flush($pending, $report, $dryRun, $observer);

        $report->deleted = $dryRun
            ? $this->repository->countAbsent($protectedKeys)
            : $this->repository->deleteAbsent($protectedKeys);

        return $report;
    }

    /**
     * @param list<array<string, mixed>> $pending
     * @return list<array<string, mixed>>
     */
    private function flushIfFull(
        array $pending,
        ImportReport $report,
        bool $dryRun,
        ?ImportObserver $observer,
    ): array {
        if (count($pending) < self::BATCH_SIZE) {
            return $pending;
        }

        $this->flush($pending, $report, $dryRun, $observer);

        return [];
    }

    /**
     * Resolves stored state for every accepted row in the buffer, then emits
     * all decisions in the order they appeared in the file.
     *
     * @param list<array<string, mixed>> $pending
     */
    private function flush(
        array $pending,
        ImportReport $report,
        bool $dryRun,
        ?ImportObserver $observer,
    ): void {
        if ($pending === []) {
            return;
        }

        $accepted = array_values(array_filter(
            $pending,
            static fn (array $item): bool => $item['row'] instanceof EnrolmentRow,
        ));

        $stored = [];

        if ($accepted !== []) {
            $keys = array_map(
                static fn (array $item): array => [
                    'email' => $item['row']->email,
                    'course_code' => $item['row']->courseCode,
                ],
                $accepted,
            );
            $stored = $this->repository->findByKeys($keys);
        }

        foreach ($pending as $item) {
            if (!$item['row'] instanceof EnrolmentRow) {
                $this->observe(
                    $observer,
                    $item['line'],
                    $item['action'],
                    $item['reason'],
                    $item['detail'],
                    $item['source'],
                );

                continue;
            }

            $this->classifyAccepted(
                $item['line'],
                $item['row'],
                $item['source'],
                $item['warning'] ?? null,
                $stored,
                $report,
                $dryRun,
                $observer,
            );
        }
    }

    /**
     * @param array<string, StoredEnrolment> $stored
     */
    private function classifyAccepted(
        int $line,
        EnrolmentRow $row,
        CsvRow $source,
        ?string $warning,
        array $stored,
        ImportReport $report,
        bool $dryRun,
        ?ImportObserver $observer,
    ): void {
        $existing = $stored[StoredEnrolment::key($row->email, $row->courseCode)] ?? null;

        if ($existing === null) {
            $report->created++;
            $report->classify($line, Action::Create, Reason::Ok);
            $this->observe($observer, $line, Action::Create, Reason::Ok, 'new enrolment', $source, $warning);

            if (!$dryRun && $this->repository->create($row)) {
                $report->written++;
            }

            $this->warn($report, $line, $warning);

            return;
        }

        if ($existing->matches($row)) {
            $report->unchanged++;
            $report->classify($line, Action::Unchanged, Reason::Ok);
            $this->observe(
                $observer,
                $line,
                Action::Unchanged,
                Reason::Ok,
                'matches the stored enrolment',
                $source,
                $warning,
            );
            $this->warn($report, $line, $warning);

            return;
        }

        if ($row->sourceUpdatedAt->getTimestamp() >= $existing->sourceUpdatedAt) {
            $report->updated++;
            $report->classify($line, Action::Update, Reason::Ok);
            $this->observe(
                $observer,
                $line,
                Action::Update,
                Reason::Ok,
                'replaces the stored enrolment',
                $source,
                $warning,
            );

            if (!$dryRun && $this->repository->update($row)) {
                $report->written++;
            }

            $this->warn($report, $line, $warning);

            return;
        }

        $detail = sprintf(
            'source_updated_at %s is older than stored %s',
            $this->utc($row->sourceUpdatedAt->getTimestamp()),
            $this->utc($existing->sourceUpdatedAt),
        );
        $report->skip($line, Reason::StaleSource, $detail);
        $this->observe($observer, $line, Action::Skip, Reason::StaleSource, $detail, $source, $warning);
    }

    private function warn(ImportReport $report, int $line, ?string $warning): void
    {
        if ($warning !== null) {
            $report->warn($line, $warning);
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

    private function observe(
        ?ImportObserver $observer,
        int $line,
        Action $action,
        Reason $reason,
        string $detail,
        CsvRow $source,
        ?string $warning = null,
    ): void {
        $observer?->row(new ClassifiedRow($line, $action, $reason, $detail, $warning, $source));
    }

    private function utc(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
