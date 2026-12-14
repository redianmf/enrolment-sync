<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Database\PdoImportTransaction;
use App\Import\Csv\Reader;
use App\Import\Importer;
use App\Import\Repository\EnrolmentRepository;
use App\Import\Resolve\InFileResolver;
use App\Import\Row\EnrolmentRow;
use App\Import\Row\Normalizer;
use App\Import\Row\Validator;
use App\Repository\PdoEnrolmentRepository;
use DateTimeZone;
use PDO;
use RuntimeException;

/**
 * Applying is the only operation that mutates data. These tests prove the
 * guarantees the brief asks for: one transaction, a serialising lock,
 * reconciliation that never touches protected rows, and no partial state.
 */
final class ApplyTransactionTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateEnrolments();
    }

    public function testUnchangedRowsNeverReachSql(): void
    {
        $this->import('diff/seed.csv');
        $before = $this->xminSnapshot();

        $second = $this->import('diff/seed.csv');

        self::assertStringContainsString('Rows created: 0', $second['stdout']);
        self::assertStringContainsString('Rows updated: 0', $second['stdout']);
        self::assertStringContainsString('Rows unchanged: 2', $second['stdout']);
        self::assertStringContainsString('Rows written: 0', $second['stdout']);
        self::assertSame(
            $before,
            $this->xminSnapshot(),
            'A row that was not written must keep its transaction id.',
        );
    }

    public function testStoredRowsAbsentFromTheFileAreDeleted(): void
    {
        $this->import('reconcile/seed_three.csv');

        $result = $this->import('reconcile/keep_two.csv');

        self::assertStringContainsString('Rows deleted: 1', $result['stdout']);
        self::assertSame(['user1@example.com', 'user2@example.com'], $this->storedEmails());
    }

    public function testAConflictedPersonCourseIsProtectedFromDeletion(): void
    {
        $this->import('reconcile/seed_three.csv');

        $result = $this->import('reconcile/protect_conflict.csv');

        self::assertStringContainsString('Rows conflicted: 2', $result['stdout']);
        self::assertStringContainsString('Rows deleted: 1', $result['stdout']);
        self::assertSame(
            ['user1@example.com', 'user2@example.com'],
            $this->storedEmails(),
            'Only user3 was absent from the file.',
        );
        self::assertSame('teacher', $this->storedRole('user2@example.com'), 'The stored role must stay untouched.');
    }

    public function testInvalidAndStaleRowsProtectTheirStoredEnrolments(): void
    {
        $this->import('reconcile/seed_three.csv');

        $result = $this->import('reconcile/protect_invalid_and_stale.csv');

        self::assertStringContainsString('Rows rejected: 1', $result['stdout']);
        self::assertStringContainsString('Rows skipped: 1', $result['stdout']);
        self::assertStringContainsString('Rows deleted: 1', $result['stdout']);
        self::assertSame(['user1@example.com', 'user2@example.com'], $this->storedEmails());
        self::assertSame('student', $this->storedRole('user1@example.com'));
        self::assertSame('teacher', $this->storedRole('user2@example.com'));
    }

    public function testFailureMidApplyLeavesNoPartialState(): void
    {
        $repository = $this->repositoryThatFailsOnTheSecondCreate();
        $validator = new Validator(new Normalizer(new DateTimeZone('Pacific/Auckland')));
        $importer = new Importer(
            new Reader(),
            $validator,
            new InFileResolver($validator),
            $repository,
            new PdoImportTransaction($this->pdo),
        );

        try {
            $importer->import($this->fixture('diff/seed.csv'));
            self::fail('The injected failure should have propagated.');
        } catch (RuntimeException $exception) {
            self::assertSame('injected failure', $exception->getMessage());
        }

        self::assertSame(0, $this->storedRowCount(), 'The first insert must have been rolled back.');

        $retry = $this->import('diff/seed.csv');

        self::assertStringContainsString('Rows written: 2', $retry['stdout']);
        self::assertSame(2, $this->storedRowCount(), 'A clean retry must succeed.');
    }

    public function testConcurrentAppliesSerialiseInsteadOfDuplicating(): void
    {
        $first = $this->startImport('diff/seed.csv');
        $second = $this->startImport('diff/seed.csv');

        $results = [
            $this->finishImport($first),
            $this->finishImport($second),
        ];

        $created = 0;

        foreach ($results as $result) {
            self::assertSame(0, $result['exit'], $result['stderr']);
            preg_match('/Rows created: (\d+)/', $result['stdout'], $match);
            $created += (int) ($match[1] ?? 0);
        }

        self::assertSame(2, $created, 'Exactly one apply may create the two rows.');
        self::assertSame(['user1@example.com', 'user2@example.com'], $this->storedEmails());
    }

    private function repositoryThatFailsOnTheSecondCreate(): EnrolmentRepository
    {
        return new class($this->pdo) implements EnrolmentRepository {
            private PdoEnrolmentRepository $inner;

            private int $creates = 0;

            public function __construct(PDO $pdo)
            {
                $this->inner = new PdoEnrolmentRepository($pdo);
            }

            public function findByKeys(array $keys): array
            {
                return $this->inner->findByKeys($keys);
            }

            public function create(EnrolmentRow $row): bool
            {
                $this->creates++;

                if ($this->creates === 2) {
                    throw new RuntimeException('injected failure');
                }

                return $this->inner->create($row);
            }

            public function update(EnrolmentRow $row): bool
            {
                return $this->inner->update($row);
            }

            public function countAbsent(array $protectedKeys): int
            {
                return $this->inner->countAbsent($protectedKeys);
            }

            public function deleteAbsent(array $protectedKeys): int
            {
                return $this->inner->deleteAbsent($protectedKeys);
            }
        };
    }

    /**
     * @return array<string, string>
     */
    private function xminSnapshot(): array
    {
        return $this->pdo
            ->query('SELECT email, xmin::text AS xmin FROM enrolments ORDER BY email')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /**
     * @return list<string>
     */
    private function storedEmails(): array
    {
        return $this->pdo
            ->query('SELECT email FROM enrolments ORDER BY email')
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    private function storedRole(string $email): string
    {
        $statement = $this->pdo->prepare('SELECT role FROM enrolments WHERE email = ?');
        $statement->execute([$email]);

        return (string) $statement->fetchColumn();
    }

    private function storedRowCount(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startImport(string $fixture): array
    {
        $process = proc_open(
            [PHP_BINARY, $this->root . '/bin/sync', 'import', '--file', $this->fixture($fixture)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );

        self::assertIsResource($process, 'Unable to start the CLI process.');

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $started
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function finishImport(array $started): array
    {
        $stdout = stream_get_contents($started['pipes'][1]);
        $stderr = stream_get_contents($started['pipes'][2]);

        fclose($started['pipes'][1]);
        fclose($started['pipes'][2]);

        $exit = proc_close($started['process']);

        return [
            'exit' => $exit,
            'stdout' => $stdout === false ? '' : $stdout,
            'stderr' => $stderr === false ? '' : $stderr,
        ];
    }

    /**
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function import(string $fixture): array
    {
        $result = $this->runCli(['import', '--file', $this->fixture($fixture)]);

        self::assertSame(0, $result['exit'], $result['stderr']);

        return $result;
    }
}
