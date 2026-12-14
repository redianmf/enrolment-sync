<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Import\Csv\Reader;
use App\Import\Importer;
use App\Import\Resolve\InFileResolver;
use App\Import\Row\Normalizer;
use App\Import\Row\Validator;
use App\Database\PdoImportTransaction;
use App\Repository\PdoEnrolmentRepository;
use DateTimeZone;

/**
 * A file that disagrees with itself is resolved before storage is consulted.
 * Every test drives the CLI, so what is asserted is what an operator would see.
 */
final class InFileResolutionTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateEnrolments();
    }

    public function testDifferentRolesForOnePersonAndCourseConflictOnEveryRow(): void
    {
        $result = $this->import('in_file/conflict_same_person_course.csv');

        self::assertStringContainsString('Rows conflicted: 2', $result['stdout']);
        self::assertStringContainsString('line 1: role_conflict_in_file', $result['stdout']);
        self::assertStringContainsString('line 2: role_conflict_in_file', $result['stdout']);
        self::assertStringContainsString('student and teacher', $result['stdout']);
        self::assertStringContainsString('Rows written: 1', $result['stdout']);

        self::assertSame(
            ['user2@example.com'],
            $this->storedEmails(),
            'Neither side of a conflict may be chosen silently.',
        );
    }

    public function testRepeatedPersonCourseRoleKeepsTheFirstOccurrence(): void
    {
        $result = $this->import('in_file/duplicate_same_role.csv');

        self::assertStringContainsString('Rows skipped: 1', $result['stdout']);
        self::assertStringContainsString('line 2: duplicate_in_file', $result['stdout']);
        self::assertStringContainsString('duplicate of line 1', $result['stdout']);
        self::assertStringContainsString('Rows written: 2', $result['stdout']);
        self::assertSame(['user1@example.com', 'user2@example.com'], $this->storedEmails());
    }

    public function testLaterRepeatWithAnOlderTimestampIsStale(): void
    {
        $result = $this->import('in_file/stale_repeat.csv');

        self::assertStringContainsString('Rows skipped: 1', $result['stdout']);
        self::assertStringContainsString('line 2: stale_source', $result['stdout']);
        self::assertStringContainsString('older than line 1', $result['stdout']);
        self::assertStringContainsString('Rows written: 2', $result['stdout']);

        $stored = $this->pdo
            ->query("SELECT source_updated_at AT TIME ZONE 'UTC' FROM enrolments WHERE email = 'user1@example.com'")
            ->fetchColumn();

        self::assertSame(
            '2026-02-09 19:00:00',
            $stored,
            'The first occurrence must win (2026-02-10 08:00 Auckland is 19:00 UTC the day before).',
        );
    }

    public function testAnInvalidRowTakesNoPartInConflictDetection(): void
    {
        $result = $this->import('in_file/invalid_takes_no_part.csv');

        self::assertStringContainsString('Rows rejected: 2', $result['stdout']);
        self::assertStringContainsString('line 2: bad_date', $result['stdout']);
        self::assertStringContainsString('line 4: bad_date', $result['stdout']);
        self::assertStringContainsString('Rows skipped: 0', $result['stdout']);
        self::assertStringContainsString('Rows conflicted: 0', $result['stdout']);
        self::assertStringNotContainsString('role_conflict_in_file', $result['stdout']);
        self::assertStringContainsString('Rows written: 2', $result['stdout']);
    }

    public function testRoleDifferencesAcrossDifferentCoursesAreNotConflicts(): void
    {
        $result = $this->import('in_file/roles_scoped_by_course.csv');

        self::assertStringContainsString('Rows conflicted: 0', $result['stdout']);
        self::assertStringContainsString('Rows written: 2', $result['stdout']);
        self::assertCount(2, $this->storedEmails());
    }

    public function testClassifyingTheSameFileTwiceIsIdentical(): void
    {
        $arguments = ['import', '--file', $this->fixture('in_file/conflict_same_person_course.csv'), '--dry-run'];

        $first = $this->runCli($arguments);
        $second = $this->runCli($arguments);

        self::assertSame(0, $first['exit'], $first['stderr']);
        self::assertSame($first['stdout'], $second['stdout']);
    }

    public function testTwoHundredThousandRowsAreClassifiedWithinTheMemoryLimit(): void
    {
        $path = $this->generateLargeFile(200_000);

        try {
            $validator = new Validator(new Normalizer(new DateTimeZone('Pacific/Auckland')));
            $importer = new Importer(
                new Reader(),
                $validator,
                new InFileResolver($validator),
                new PdoEnrolmentRepository($this->pdo),
                new PdoImportTransaction($this->pdo),
            );

            memory_reset_peak_usage();

            $report = $importer->import($path, true);

            $peak = memory_get_peak_usage(true);

            self::assertSame(200_000, $report->rows);
            self::assertSame(0, $report->rejected());
            self::assertSame(0, $report->skipped());
            self::assertSame(0, $report->conflicted());
            self::assertSame('128M', ini_get('memory_limit'), 'The limit must not be raised for the test.');
            self::assertLessThan(
                128 * 1024 * 1024,
                $peak,
                sprintf('Peak memory was %.1f MB.', $peak / 1024 / 1024),
            );
        } finally {
            unlink($path);
        }
    }

    /**
     * Writes unique rows so the index is at its largest: one person-course key
     * per row, with no duplicate to collapse the workload.
     */
    private function generateLargeFile(int $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'enrolments-large-');
        $handle = fopen($path, 'wb');

        self::assertIsResource($handle);

        fwrite(
            $handle,
            "email,first_name,last_name,course_code,role,status,starts_at,ends_at,source_updated_at\n",
        );

        for ($index = 1; $index <= $rows; $index++) {
            fwrite($handle, sprintf(
                "user%d@example.com,First,Last,COURSE%03d,student,active,"
                . "2026-03-01T09:00:00,2026-06-01T17:00:00,2026-02-01T08:00:00\n",
                $index,
                $index % 500,
            ));
        }

        fclose($handle);

        return $path;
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

    /**
     * @return list<string>
     */
    private function storedEmails(): array
    {
        return $this->pdo
            ->query('SELECT email FROM enrolments ORDER BY email')
            ->fetchAll(\PDO::FETCH_COLUMN);
    }
}
