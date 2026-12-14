<?php

declare(strict_types=1);

namespace App\Tests\Integration;

/**
 * Surviving file rows are compared with stored state. Each test seeds the
 * table through the CLI, then imports a second file and checks both the
 * classification and the resulting table.
 */
final class StoredDiffTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateEnrolments();
    }

    public function testAbsentRowsAreCreated(): void
    {
        $result = $this->import('diff/seed.csv');

        self::assertStringContainsString('Rows created: 2', $result['stdout']);
        self::assertStringContainsString('Rows updated: 0', $result['stdout']);
        self::assertStringContainsString('Rows unchanged: 0', $result['stdout']);
        self::assertStringContainsString('Rows written: 2', $result['stdout']);
    }

    public function testIdenticalRowsAreUnchangedAndARepeatedImportWritesNothing(): void
    {
        $this->import('diff/seed.csv');
        $checksum = $this->databaseChecksum();

        $second = $this->import('diff/seed.csv');

        self::assertStringContainsString('Rows created: 0', $second['stdout']);
        self::assertStringContainsString('Rows updated: 0', $second['stdout']);
        self::assertStringContainsString('Rows unchanged: 2', $second['stdout']);
        self::assertStringContainsString('Rows deleted: 0', $second['stdout']);
        self::assertStringContainsString('Rows written: 0', $second['stdout']);
        self::assertSame($checksum, $this->databaseChecksum());
    }

    public function testNewerDifferingRowIsUpdated(): void
    {
        $this->import('diff/seed.csv');

        $result = $this->import('diff/newer.csv');

        self::assertStringContainsString('Rows created: 0', $result['stdout']);
        self::assertStringContainsString('Rows updated: 1', $result['stdout']);
        self::assertStringContainsString('Rows unchanged: 1', $result['stdout']);
        self::assertSame('teacher', $this->storedRole('user1@example.com'));
    }

    public function testEqualTimestampDifferingRowIsUpdated(): void
    {
        $this->import('diff/seed.csv');

        $result = $this->import('diff/equal.csv');

        self::assertStringContainsString('Rows updated: 1', $result['stdout']);
        self::assertStringContainsString('Rows skipped: 0', $result['stdout']);
        self::assertSame('teacher', $this->storedRole('user1@example.com'));
    }

    public function testOlderDifferingRowIsSkippedAndShowsTheStoredTimestamp(): void
    {
        $this->import('diff/seed.csv');

        $result = $this->import('diff/older.csv');

        self::assertStringContainsString('Rows updated: 0', $result['stdout']);
        self::assertStringContainsString('Rows skipped: 1', $result['stdout']);
        self::assertStringContainsString('line 1: stale_source', $result['stdout']);
        self::assertStringContainsString('2026-01-10T08:00:00Z', $result['stdout']);
        self::assertStringContainsString('stored 2026-02-10T08:00:00Z', $result['stdout']);
        self::assertSame('student', $this->storedRole('user1@example.com'));
    }

    public function testDryRunLeavesTheDatabaseByteIdentical(): void
    {
        $this->import('diff/seed.csv');
        $checksum = $this->databaseChecksum();

        $result = $this->runCli([
            'import',
            '--file',
            $this->fixture('diff/dry_run_changes.csv'),
            '--dry-run',
        ]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('Rows created: 1', $result['stdout']);
        self::assertStringContainsString('Rows updated: 1', $result['stdout']);
        self::assertStringContainsString('Rows deleted: 1', $result['stdout']);
        self::assertStringContainsString('Rows written: 0 (dry run, nothing written)', $result['stdout']);
        self::assertSame($checksum, $this->databaseChecksum());
    }

    public function testEmailCaseDifferenceMatchesTheStoredPerson(): void
    {
        $this->import('diff/seed.csv');

        $result = $this->import('diff/uppercase_email.csv');

        self::assertStringContainsString('Rows created: 0', $result['stdout']);
        self::assertStringContainsString('Rows updated: 1', $result['stdout']);
        self::assertStringContainsString('Rows deleted: 0', $result['stdout']);
        self::assertSame('assistant', $this->storedRole('user1@example.com'));
        self::assertSame(2, (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }

    /**
     * A deterministic textual dump of every stored column. If a dry run
     * touched any value, including updated_at, this changes.
     */
    private function databaseChecksum(): string
    {
        return (string) $this->pdo
            ->query("SELECT md5(coalesce(string_agg(e::text, E'\\n' ORDER BY e.id), '')) FROM enrolments e")
            ->fetchColumn();
    }

    private function storedRole(string $email): string
    {
        $statement = $this->pdo->prepare('SELECT role FROM enrolments WHERE email = ?');
        $statement->execute([$email]);

        return (string) $statement->fetchColumn();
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
