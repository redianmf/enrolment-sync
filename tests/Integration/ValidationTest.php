<?php

declare(strict_types=1);

namespace App\Tests\Integration;

/**
 * Row-level validation, driven through the CLI seam so the tests see exactly
 * what an operator sees: a report that names the data line and the reason, and
 * a database that only ever receives accepted rows.
 */
final class ValidationTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateEnrolments();
    }

    public function testInvalidEmailIsRejectedOnItsOwnLine(): void
    {
        $result = $this->import('validation/invalid_email.csv');

        self::assertStringContainsString('Rows read: 1', $result['stdout']);
        self::assertStringContainsString('Rows rejected: 1', $result['stdout']);
        self::assertStringContainsString('line 1: invalid_email', $result['stdout']);
        self::assertSame(0, $this->storedRowCount(), 'A rejected row must never reach storage.');
    }

    public function testMissingFieldNamesTheField(): void
    {
        $result = $this->import('validation/missing_field.csv');

        self::assertStringContainsString('line 1: missing_field', $result['stdout']);
        self::assertStringContainsString('course_code', $result['stdout']);
        self::assertSame(0, $this->storedRowCount());
    }

    public function testBadDateIsRejected(): void
    {
        $result = $this->import('validation/bad_date.csv');

        self::assertStringContainsString('line 1: bad_date', $result['stdout']);
        self::assertStringContainsString('starts_at', $result['stdout']);
        self::assertSame(0, $this->storedRowCount());
    }

    public function testEndsBeforeStartIsRejected(): void
    {
        $result = $this->import('validation/ends_before_start.csv');

        self::assertStringContainsString('line 1: ends_before_start', $result['stdout']);
        self::assertStringContainsString('before starts_at', $result['stdout']);
        self::assertSame(0, $this->storedRowCount());
    }

    public function testEachRowReportsExactlyOneReason(): void
    {
        $result = $this->import('validation/both_defects.csv');

        self::assertStringContainsString('Rows rejected: 2', $result['stdout']);
        self::assertStringContainsString('line 1: missing_field', $result['stdout']);
        self::assertStringContainsString('line 2: invalid_email', $result['stdout']);
        self::assertStringNotContainsString('bad_date', $result['stdout']);
        self::assertSame(0, $this->storedRowCount());
    }

    public function testBothNamesBlankIsRejectedButOneBlankIsAcceptedWithAWarning(): void
    {
        $result = $this->import('validation/names.csv');

        self::assertStringContainsString('Rows read: 4', $result['stdout']);
        self::assertStringContainsString('Rows rejected: 1', $result['stdout']);
        self::assertStringContainsString('Rows written: 3', $result['stdout']);
        self::assertStringContainsString('line 1: missing_field', $result['stdout']);
        self::assertStringContainsString('first_name and last_name', $result['stdout']);
        self::assertStringContainsString('Warnings: 2', $result['stdout']);
        self::assertStringContainsString('line 2: first_name is empty', $result['stdout']);
        self::assertStringContainsString('line 3: last_name is empty', $result['stdout']);

        $rows = $this->pdo
            ->query("SELECT email, first_name, last_name FROM enrolments ORDER BY email")
            ->fetchAll();

        self::assertCount(3, $rows);
        self::assertSame('user2@example.com', $rows[0]['email']);
        self::assertSame('', $rows[0]['first_name']);
        self::assertSame('user3@example.com', $rows[1]['email']);
        self::assertSame('', $rows[1]['last_name']);
    }

    public function testUnknownEnumNamesTheOffendingValue(): void
    {
        $result = $this->import('validation/unknown_enum.csv');

        self::assertStringContainsString('Rows rejected: 2', $result['stdout']);
        self::assertStringContainsString('line 1: missing_field', $result['stdout']);
        self::assertStringContainsString('"tutor"', $result['stdout']);
        self::assertStringContainsString('line 2: missing_field', $result['stdout']);
        self::assertStringContainsString('"withdrawn"', $result['stdout']);
        self::assertStringContainsString('Rows written: 1', $result['stdout']);

        $row = $this->pdo
            ->query("SELECT email, role, status FROM enrolments")
            ->fetch();

        self::assertSame('user3@example.com', $row['email']);
        self::assertSame('teacher', $row['role'], 'Whitespace and case should be tolerated.');
        self::assertSame('active', $row['status'], 'Whitespace and case should be tolerated.');
    }

    public function testOneMalformedEmailLeavesTheOtherRowsUntouched(): void
    {
        $result = $this->import('validation/mixed.csv');

        self::assertStringContainsString('Rows read: 4', $result['stdout']);
        self::assertStringContainsString('Rows rejected: 1', $result['stdout']);
        self::assertStringContainsString('Rows written: 3', $result['stdout']);
        self::assertStringContainsString('line 2: invalid_email', $result['stdout']);

        $emails = $this->pdo
            ->query('SELECT email FROM enrolments ORDER BY email')
            ->fetchAll(\PDO::FETCH_COLUMN);

        self::assertSame(
            ['user1@example.com', 'user3@example.com', 'user4@example.com'],
            $emails,
        );
    }

    public function testAmbiguousLocalTimeUsesEarlierInstantAndNonexistentTimeIsRejected(): void
    {
        $result = $this->import('validation/dst.csv');

        self::assertStringContainsString('Rows rejected: 1', $result['stdout']);
        self::assertStringContainsString('line 2: bad_date', $result['stdout']);
        self::assertStringContainsString('Rows written: 1', $result['stdout']);

        $startsAtUtc = $this->pdo
            ->query("SELECT starts_at AT TIME ZONE 'UTC' AS starts_at_utc FROM enrolments")
            ->fetchColumn();

        self::assertSame(
            '2026-04-04 13:30:00',
            $startsAtUtc,
            'The first of two 02:30 wall times (UTC+13) should win.',
        );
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

    private function storedRowCount(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }
}
