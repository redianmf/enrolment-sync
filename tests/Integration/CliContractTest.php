<?php

declare(strict_types=1);

namespace App\Tests\Integration;

/**
 * The CLI is the reviewer's surface. This test pins the JSON contract
 * literally, proves every reason code and action is reachable, and checks that
 * every error path exits without a stack trace.
 */
final class CliContractTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateEnrolments();
    }

    public function testJsonIsExactlyOneCompactLineWithOnlyTheContractKeys(): void
    {
        $result = $this->runCli([
            'import',
            '--file',
            $this->fixture('contract/json_two_rows.csv'),
            '--dry-run',
            '--format=json',
        ]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"},'
            . '{"line":2,"action":"skip","reason":"invalid_email"}]}' . PHP_EOL,
            $result['stdout'],
        );
    }

    public function testAllEightReasonsAndAllFiveActionsAreReachable(): void
    {
        $this->import('contract/seed.csv');

        $result = $this->runCli([
            'import',
            '--file',
            $this->fixture('contract/all_reasons.csv'),
            '--dry-run',
            '--format=json',
        ]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringNotContainsString("\n", rtrim($result['stdout'], "\n"), 'JSON must be one line.');

        $decoded = json_decode(trim($result['stdout']), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['rows'], array_keys($decoded));
        self::assertCount(12, $decoded['rows']);

        $actual = [];

        foreach ($decoded['rows'] as $row) {
            self::assertSame(['line', 'action', 'reason'], array_keys($row));
            $actual[] = [$row['line'], $row['action'], $row['reason']];
        }

        self::assertSame([
            [1, 'update', 'ok'],
            [2, 'skip', 'invalid_email'],
            [3, 'skip', 'missing_field'],
            [4, 'skip', 'bad_date'],
            [5, 'skip', 'ends_before_start'],
            [6, 'skip', 'duplicate_in_file'],
            [7, 'create', 'ok'],
            [8, 'skip', 'stale_source'],
            [9, 'conflict', 'role_conflict_in_file'],
            [10, 'conflict', 'role_conflict_in_file'],
            [11, 'unchanged', 'ok'],
            [12, 'create', 'ok'],
        ], $actual);

        self::assertSame([
            'bad_date',
            'duplicate_in_file',
            'ends_before_start',
            'invalid_email',
            'missing_field',
            'ok',
            'role_conflict_in_file',
            'stale_source',
        ], $this->sortedReasons($decoded['rows']));

        self::assertSame(
            ['conflict', 'create', 'skip', 'unchanged', 'update'],
            $this->sortedUnique(array_column($decoded['rows'], 'action')),
        );
    }

    public function testTextOutputShowsTheSameCountsWithDetailsAndWarnings(): void
    {
        $this->import('contract/seed.csv');

        $result = $this->runCli([
            'import',
            '--file',
            $this->fixture('contract/all_reasons.csv'),
            '--dry-run',
            '--format=text',
        ]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('Rows created: 2', $result['stdout']);
        self::assertStringContainsString('Rows updated: 1', $result['stdout']);
        self::assertStringContainsString('Rows unchanged: 1', $result['stdout']);
        self::assertStringContainsString('Rows deleted: 0', $result['stdout']);
        self::assertStringContainsString('Rows rejected: 4', $result['stdout']);
        self::assertStringContainsString('Rows skipped: 2', $result['stdout']);
        self::assertStringContainsString('Rows conflicted: 2', $result['stdout']);
        self::assertStringContainsString('line 2: invalid_email', $result['stdout']);
        self::assertStringContainsString('line 4: bad_date', $result['stdout']);
        self::assertStringContainsString('line 6: duplicate_in_file', $result['stdout']);
        self::assertStringContainsString('line 8: stale_source', $result['stdout']);
        self::assertStringContainsString('line 9: role_conflict_in_file', $result['stdout']);
        self::assertStringContainsString('Warnings: 1', $result['stdout']);
        self::assertStringContainsString('line 12: last_name is empty', $result['stdout']);
    }

    public function testInvalidArgumentsExitTwoWithUsageOnStderr(): void
    {
        foreach ([
            ['import', '--file', $this->fixture('contract/json_two_rows.csv'), '--format=yaml'],
            ['import', '--file', $this->fixture('contract/json_two_rows.csv'), '--format'],
            ['import', '--file', $this->fixture('contract/json_two_rows.csv'), '--nope'],
            ['import'],
        ] as $arguments) {
            $result = $this->runCli($arguments);

            self::assertSame(2, $result['exit']);
            self::assertStringContainsString('Usage:', $result['stderr']);
            self::assertStringNotContainsString('Stack trace', $result['stderr']);
        }
    }

    public function testAMissingFileExitsOneWithAClearMessage(): void
    {
        $result = $this->runCli(['import', '--file', $this->fixture('contract/does_not_exist.csv')]);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('does not exist', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
    }

    public function testMalformedCsvExitsOneWithAClearMessage(): void
    {
        $result = $this->runCli(['import', '--file', $this->fixture('contract/duplicate_header.csv')]);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('more than once', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
    }

    public function testUnreadableFileExitsOneWithAClearMessage(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'enrolments-unreadable-');
        self::assertIsString($path);
        file_put_contents(
            $path,
            "email,first_name,last_name,course_code,role,status,starts_at,ends_at,source_updated_at\n",
        );
        chmod($path, 0);

        try {
            if (is_readable($path)) {
                $this->markTestSkipped('The test process runs as root, so permissions cannot deny a read.');
            }

            $result = $this->runCli(['import', '--file', $path]);

            self::assertSame(1, $result['exit']);
            self::assertStringContainsString('not readable', $result['stderr']);
            self::assertStringNotContainsString('Stack trace', $result['stderr']);
        } finally {
            chmod($path, 0600);
            unlink($path);
        }
    }

    public function testUnreachableDatabaseExitsOneWithoutAStackTrace(): void
    {
        $result = $this->runCli(
            ['import', '--file', $this->fixture('contract/json_two_rows.csv')],
            ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1'],
        );

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Database error', $result['stderr']);
        self::assertStringNotContainsString('Stack trace', $result['stderr']);
    }

    public function testBothReviewerCommandsSucceedAgainstAnEmptyDatabase(): void
    {
        self::assertSame(0, $this->storedRowCount());

        $json = $this->runCli([
            'import',
            '--file',
            $this->fixture('contract/json_two_rows.csv'),
            '--dry-run',
            '--format=json',
        ]);
        $text = $this->runCli([
            'import',
            '--file',
            $this->fixture('contract/json_two_rows.csv'),
            '--dry-run',
            '--format=text',
        ]);

        self::assertSame(0, $json['exit'], $json['stderr']);
        self::assertSame(0, $text['exit'], $text['stderr']);
        self::assertStringStartsWith('{"rows":[', $json['stdout']);
        self::assertStringContainsString('Rows read: 2', $text['stdout']);
    }

    /**
     * @param list<array{line: int, action: string, reason: string}> $rows
     * @return list<string>
     */
    private function sortedReasons(array $rows): array
    {
        return $this->sortedUnique(array_column($rows, 'reason'));
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sortedUnique(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    private function storedRowCount(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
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
