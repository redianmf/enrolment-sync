<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Database\SchemaInstaller;

final class ImportCleanFileTest extends IntegrationTestCase
{
    public function testCleanFileStoresNormalisedRows(): void
    {
        $this->truncateEnrolments();

        $result = $this->runCli(['import', '--file', $this->fixture('clean_three_rows.csv')]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('Rows written: 3', $result['stdout']);

        $rows = $this->pdo
            ->query('SELECT email, role, starts_at AT TIME ZONE \'UTC\' AS starts_at_utc FROM enrolments ORDER BY email')
            ->fetchAll();

        self::assertCount(3, $rows);
        self::assertSame('user3@example.com', $rows[2]['email'], 'The email should be lowercased.');
        self::assertSame('teacher', $rows[2]['role'], 'The role should be trimmed and lowercased.');
        self::assertSame(
            '2026-03-16 20:00:00',
            $rows[2]['starts_at_utc'],
            'Local Pacific/Auckland summer time (UTC+13) should be stored as UTC.',
        );
    }

    public function testImportWithoutSchemaExplainsWhatToDo(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS enrolments');

        try {
            $result = $this->runCli(['import', '--file', $this->fixture('clean_three_rows.csv')]);

            self::assertSame(1, $result['exit']);
            self::assertStringContainsString('create-schema', $result['stderr']);
            self::assertStringNotContainsString('Stack trace', $result['stderr']);
        } finally {
            (new SchemaInstaller($this->pdo, $this->root . '/db/schema.sql'))->install();
        }
    }

    public function testMissingRequiredColumnIsReportedClearly(): void
    {
        $result = $this->runCli(['import', '--file', $this->fixture('missing_course_column.csv')]);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('course_code', $result['stderr']);
    }

    public function testMissingFileIsReportedClearly(): void
    {
        $result = $this->runCli(['import', '--file', $this->fixture('does_not_exist.csv')]);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('does not exist', $result['stderr']);
    }

    public function testUnknownOptionExitsWithUsage(): void
    {
        $result = $this->runCli(['import', '--nope']);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('Usage:', $result['stderr']);
    }
}
