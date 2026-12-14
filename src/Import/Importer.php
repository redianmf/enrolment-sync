<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Classify\Reason;
use App\Import\Csv\Reader;
use App\Import\Resolve\InFileResolver;
use App\Import\Row\Validator;
use PDO;
use PDOStatement;

/**
 * The only place that writes enrolments.
 *
 * Classification happens in precedence order before anything is written: the
 * whole file is indexed first, so a role conflict anywhere is visible at every
 * line of the group, and a repeated row can lose to the earlier one. Only rows
 * that survive every check reach storage.
 */
final class Importer
{
    private PDOStatement $insert;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Reader $reader,
        private readonly Validator $validator,
        private readonly InFileResolver $resolver,
    ) {
        $this->insert = $this->pdo->prepare(
            'INSERT INTO enrolments
                (email, first_name, last_name, course_code, role, status,
                 starts_at, ends_at, source_updated_at)
             VALUES
                (:email, :first_name, :last_name, :course_code, :role, :status,
                 :starts_at, :ends_at, :source_updated_at)
             ON CONFLICT ON CONSTRAINT enrolments_person_course_unique DO NOTHING',
        );
    }

    public function import(string $path, bool $dryRun = false): ImportReport
    {
        $report = new ImportReport();
        $resolution = $this->resolver->resolve($this->reader->read($path));

        foreach ($this->reader->read($path) as $line => $rawRow) {
            $report->rows++;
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

            if ($outcome->warning !== null) {
                $report->warn($line, $outcome->warning);
            }

            if ($dryRun) {
                continue;
            }

            $this->insert->execute($row->toSqlParameters());
            $report->written += $this->insert->rowCount();
        }

        return $report;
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
}
