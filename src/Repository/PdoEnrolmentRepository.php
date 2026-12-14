<?php

declare(strict_types=1);

namespace App\Repository;

use App\Import\Repository\EnrolmentRepository;
use App\Import\Row\EnrolmentRow;
use App\Import\Row\StoredEnrolment;
use PDO;
use PDOStatement;

/**
 * PDO implementation of the import core's storage port.
 *
 * Lookups are batched because the classifier may see hundreds of thousands of
 * rows: one query per row would dominate the import. Writes stay behind the
 * same port so the apply transaction can reuse them unchanged.
 */
final class PdoEnrolmentRepository implements EnrolmentRepository
{
    private PDOStatement $insert;

    private PDOStatement $update;

    public function __construct(private readonly PDO $pdo)
    {
        $this->insert = $this->pdo->prepare(
            'INSERT INTO enrolments
                (email, first_name, last_name, course_code, role, status,
                 starts_at, ends_at, source_updated_at)
             VALUES
                (:email, :first_name, :last_name, :course_code, :role, :status,
                 :starts_at, :ends_at, :source_updated_at)
             ON CONFLICT ON CONSTRAINT enrolments_person_course_unique DO NOTHING',
        );

        $this->update = $this->pdo->prepare(
            'UPDATE enrolments
                SET first_name = :first_name,
                    last_name = :last_name,
                    role = :role,
                    status = :status,
                    starts_at = :starts_at,
                    ends_at = :ends_at,
                    source_updated_at = :set_source_updated_at,
                    updated_at = now()
              WHERE email = :email
                AND course_code = :course_code
                AND source_updated_at <= :guard_source_updated_at',
        );
    }

    public function findByKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $parameters = [];

        foreach ($keys as $key) {
            $parameters[] = $key['email'];
            $parameters[] = $key['course_code'];
        }

        $statement = $this->pdo->prepare(sprintf(
            "SELECT email, first_name, last_name, course_code, role, status,
                    extract(epoch FROM starts_at)::bigint AS starts_at,
                    extract(epoch FROM ends_at)::bigint AS ends_at,
                    extract(epoch FROM source_updated_at)::bigint AS source_updated_at
               FROM enrolments
              WHERE (email, course_code) IN (%s)",
            implode(', ', array_fill(0, count($keys), '(?, ?)')),
        ));

        $statement->execute($parameters);
        $stored = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $record) {
            $enrolment = new StoredEnrolment(
                email: $record['email'],
                firstName: $record['first_name'],
                lastName: $record['last_name'],
                courseCode: $record['course_code'],
                role: $record['role'],
                status: $record['status'],
                startsAt: (int) $record['starts_at'],
                endsAt: (int) $record['ends_at'],
                sourceUpdatedAt: (int) $record['source_updated_at'],
            );

            $stored[StoredEnrolment::key($enrolment->email, $enrolment->courseCode)] = $enrolment;
        }

        return $stored;
    }

    public function create(EnrolmentRow $row): bool
    {
        $this->insert->execute($row->toSqlParameters());

        return $this->insert->rowCount() > 0;
    }

    public function update(EnrolmentRow $row): bool
    {
        // Native prepared statements do not allow one named parameter to be
        // used twice, so the guard gets its own name.
        $parameters = $row->toSqlParameters();
        $parameters['set_source_updated_at'] = $parameters['source_updated_at'];
        $parameters['guard_source_updated_at'] = $parameters['source_updated_at'];
        unset($parameters['source_updated_at']);

        $this->update->execute($parameters);

        return $this->update->rowCount() > 0;
    }

    public function countAbsent(array $protectedKeys): int
    {
        return $this->withProtectedKeys(
            $protectedKeys,
            fn (): int => (int) $this->pdo
                ->query(sprintf(
                    'SELECT count(*) FROM enrolments e WHERE NOT EXISTS (%s)',
                    $this->absentEnrolmentsCondition(),
                ))
                ->fetchColumn(),
        );
    }

    public function deleteAbsent(array $protectedKeys): int
    {
        return $this->withProtectedKeys($protectedKeys, function (): int {
            $statement = $this->pdo->prepare(sprintf(
                'DELETE FROM enrolments e WHERE NOT EXISTS (%s)',
                $this->absentEnrolmentsCondition(),
            ));
            $statement->execute();

            return $statement->rowCount();
        });
    }

    /**
     * Stages the file's protected keys in a session-local table, so a file
     * naming hundreds of thousands of person-courses never becomes a query
     * with hundreds of thousands of placeholders.
     *
     * @param array<string, true> $protectedKeys
     */
    private function withProtectedKeys(array $protectedKeys, callable $operation): mixed
    {
        $this->pdo->exec('DROP TABLE IF EXISTS pg_temp.enrolment_sync_protected_keys');
        $this->pdo->exec(
            'CREATE TEMPORARY TABLE enrolment_sync_protected_keys (
                email text NOT NULL,
                course_code text NOT NULL
            )',
        );

        try {
            $keys = array_keys($protectedKeys);

            foreach (array_chunk($keys, 500) as $chunk) {
                $parameters = [];
                $values = [];

                foreach ($chunk as $key) {
                    [$email, $courseCode] = explode("\0", $key, 2);
                    $values[] = '(?, ?)';
                    $parameters[] = $email;
                    $parameters[] = $courseCode;
                }

                $statement = $this->pdo->prepare(sprintf(
                    'INSERT INTO enrolment_sync_protected_keys (email, course_code) VALUES %s',
                    implode(', ', $values),
                ));
                $statement->execute($parameters);
            }

            return $operation();
        } finally {
            try {
                $this->pdo->exec('DROP TABLE IF EXISTS pg_temp.enrolment_sync_protected_keys');
            } catch (\Throwable) {
                // A failed statement may have aborted the transaction; the
                // rollback drops the temporary table with everything else.
            }
        }
    }

    private function absentEnrolmentsCondition(): string
    {
        return 'SELECT 1
                  FROM enrolment_sync_protected_keys k
                 WHERE k.email = e.email
                   AND k.course_code = e.course_code';
    }
}
