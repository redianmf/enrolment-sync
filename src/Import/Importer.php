<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Csv\Reader;
use App\Import\Row\Normalizer;
use PDO;
use PDOStatement;

/**
 * Ticket 01 write path: normalise and store. Classification, per-row rejection
 * and reconciliation arrive in later tickets; this class is deliberately the
 * only place that writes so they have one seam to replace.
 */
final class Importer
{
    private PDOStatement $insert;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Reader $reader,
        private readonly Normalizer $normalizer,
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

        foreach ($this->reader->read($path) as $rawRow) {
            $row = $this->normalizer->normalise($rawRow);
            $report->rows++;

            if ($dryRun) {
                continue;
            }

            $this->insert->execute($row);
            $report->written += $this->insert->rowCount();
        }

        return $report;
    }
}
