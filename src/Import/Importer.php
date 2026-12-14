<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Csv\Reader;
use App\Import\Row\Validator;
use PDO;
use PDOStatement;

/**
 * The only place that writes enrolments.
 *
 * A row must survive validation before it can reach storage, and a rejected
 * row is recorded against its 1-based data line so the report can point at the
 * exact input that needs fixing. Classification, reconciliation and the apply
 * transaction arrive in later tickets; keeping every write here means they
 * have one seam to replace.
 */
final class Importer
{
    private PDOStatement $insert;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Reader $reader,
        private readonly Validator $validator,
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

        foreach ($this->reader->read($path) as $line => $rawRow) {
            $report->rows++;
            $outcome = $this->validator->validate($rawRow);

            if (!$outcome->isAccepted()) {
                $report->reject($line, $outcome->reason, $outcome->detail);
                continue;
            }

            if ($outcome->warning !== null) {
                $report->warn($line, $outcome->warning);
            }

            if ($dryRun) {
                continue;
            }

            $this->insert->execute($outcome->row->toSqlParameters());
            $report->written += $this->insert->rowCount();
        }

        return $report;
    }
}
