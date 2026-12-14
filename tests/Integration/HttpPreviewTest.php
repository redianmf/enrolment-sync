<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Http\AppFactory;
use App\Support\Clock;
use App\Support\Config;
use DateTimeImmutable;
use DateTimeZone;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;

/**
 * The HTTP preview surface, driven through the application seam.
 *
 * Uploads are real multipart-file objects and every request runs the real
 * Slim app against the real database. The assertions are about what a client
 * sees: the summary, the paged rows, the rejects CSV and the error envelope.
 */
final class HttpPreviewTest extends IntegrationTestCase
{
    private string $tempRoot;

    private Config $config;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->truncateEnrolments();
        $this->tempRoot = sys_get_temp_dir() . '/enrolment-http-' . bin2hex(random_bytes(6));

        if (!mkdir($this->tempRoot, 0775, true) && !is_dir($this->tempRoot)) {
            self::fail('Unable to create the temporary HTTP root.');
        }

        $this->config = $this->config();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->removeDirectory($this->tempRoot);
    }

    public function testUploadReturnsAnIdentifierAndASummaryPerAction(): void
    {
        $this->import('contract/seed.csv');

        $result = $this->upload('contract/all_reasons.csv');

        self::assertSame(201, $result['status'], $result['body']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result['json']['preview_id']);
        self::assertSame('all_reasons.csv', $result['json']['filename']);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/',
            $result['json']['expires_at'],
        );

        self::assertSame([
            'rows' => 12,
            'actions' => [
                'create' => 2,
                'update' => 1,
                'unchanged' => 1,
                'skip' => 6,
                'conflict' => 2,
            ],
            'rejected' => 4,
            'warnings' => 1,
            'deleted' => 0,
        ], $result['json']['summary']);

        $sha = hash_file('sha256', $this->fixture('contract/all_reasons.csv'));

        self::assertFileExists($this->previewsPath($result['json']['preview_id'] . '.json'));
        self::assertFileExists($this->previewsPath($result['json']['preview_id'] . '.jsonl'));
        self::assertFileExists($this->uploadsPath($sha . '.csv'));
    }

    public function testRowsMatchTheCliAndSupportFiltersAndPaging(): void
    {
        $this->import('contract/seed.csv');
        $preview = $this->upload('contract/all_reasons.csv')['json'];
        $id = $preview['preview_id'];

        $all = $this->rows($id, ['per_page' => '500']);

        self::assertSame(200, $all['status'], $all['body']);
        self::assertSame(12, $all['json']['total']);
        self::assertCount(12, $all['json']['rows']);

        $cli = $this->runCli([
            'import',
            '--file',
            $this->fixture('contract/all_reasons.csv'),
            '--dry-run',
            '--format=json',
        ]);
        self::assertSame(0, $cli['exit'], $cli['stderr']);
        $expected = json_decode(trim($cli['stdout']), true, flags: JSON_THROW_ON_ERROR)['rows'];

        self::assertSame(
            array_map(
                static fn (array $row): array => [$row['line'], $row['action'], $row['reason']],
                $expected,
            ),
            array_map(
                static fn (array $row): array => [$row['line'], $row['action'], $row['reason']],
                $all['json']['rows'],
            ),
            'The preview and the CLI must classify the same file identically.',
        );

        self::assertSame(
            ['email', 'first_name', 'last_name', 'course_code', 'role', 'status', 'starts_at', 'ends_at', 'source_updated_at'],
            array_keys($all['json']['rows'][0]['values']),
        );
        self::assertSame('last_name is empty; the enrolment was accepted', $all['json']['rows'][11]['warning']);

        $conflicts = $this->rows($id, ['action' => 'conflict']);
        self::assertSame(2, $conflicts['json']['total']);
        self::assertSame([9, 10], array_column($conflicts['json']['rows'], 'line'));

        $invalid = $this->rows($id, ['reason' => 'invalid_email']);
        self::assertSame(1, $invalid['json']['total']);
        self::assertSame(2, $invalid['json']['rows'][0]['line']);
        self::assertStringContainsString('not a valid email address', $invalid['json']['rows'][0]['detail']);

        $byEmail = $this->rows($id, ['q' => 'USER13']);
        self::assertSame(2, $byEmail['json']['total']);
        self::assertSame([7, 8], array_column($byEmail['json']['rows'], 'line'));

        $byCourse = $this->rows($id, ['q' => 'cs905']);
        self::assertSame(2, $byCourse['json']['total']);
        self::assertSame([9, 10], array_column($byCourse['json']['rows'], 'line'));

        $first = $this->rows($id, ['per_page' => '5', 'page' => '1']);
        $second = $this->rows($id, ['per_page' => '5', 'page' => '2']);
        $third = $this->rows($id, ['per_page' => '5', 'page' => '3']);

        self::assertSame(12, $first['json']['total']);
        self::assertSame(3, $first['json']['total_pages']);
        self::assertSame([1, 2, 3, 4, 5], array_column($first['json']['rows'], 'line'));
        self::assertSame([6, 7, 8, 9, 10], array_column($second['json']['rows'], 'line'));
        self::assertSame([11, 12], array_column($third['json']['rows'], 'line'));
    }

    public function testRejectsDownloadContainsOnlySkippedAndConflictedRowsWithOriginalColumns(): void
    {
        $this->import('contract/seed.csv');
        $id = $this->upload('contract/all_reasons.csv')['json']['preview_id'];

        $result = $this->send($this->clock(), 'GET', '/api/previews/' . $id . '/rejects.csv');

        self::assertSame(200, $result['status'], $result['body']);
        self::assertStringStartsWith('text/csv', $result['headers']['Content-Type'][0]);
        self::assertSame(
            'attachment; filename="rejects-' . $id . '.csv"',
            $result['headers']['Content-Disposition'][0],
        );
        self::assertArrayHasKey('X-Preview-Expires-At', $result['headers']);

        $records = $this->csvRecords($result['body']);
        self::assertSame([
            'line',
            'reason',
            'detail',
            'email',
            'first_name',
            'last_name',
            'course_code',
            'role',
            'status',
            'starts_at',
            'ends_at',
            'source_updated_at',
        ], array_shift($records));

        self::assertSame([2, 3, 4, 5, 6, 8, 9, 10], array_map(
            static fn (array $record): int => (int) $record[0],
            $records,
        ));
        self::assertSame('bad-email', $records[0][3]);
        self::assertSame('invalid_email', $records[0][1]);
        self::assertSame('duplicate of line 1', $records[4][2]);
        self::assertSame('role_conflict_in_file', $records[6][1]);
    }

    public function testOversizedFilesAreRejectedWith413(): void
    {
        $this->config = $this->config(maxUploadBytes: 200);

        $result = $this->upload('contract/json_two_rows.csv');

        self::assertSame(413, $result['status'], $result['body']);
        self::assertSame('file_too_large', $result['json']['code']);
        self::assertSame(200, $result['json']['max_bytes']);
        self::assertSame([], $this->previewFiles(), 'A rejected upload must not leave a preview.');
    }

    public function testNonCsvUploadsAreRejectedWith415(): void
    {
        $result = $this->upload('contract/json_two_rows.csv', 'notes.txt');

        self::assertSame(415, $result['status'], $result['body']);
        self::assertSame('unsupported_file_type', $result['json']['code']);
    }

    public function testNonUtf8FilesAreRejectedWith422(): void
    {
        $result = $this->uploadBytes(
            "email,first_name,last_name,course_code,role,status,starts_at,ends_at,source_updated_at\n"
            . "user1@example.com,Ari,\xFF,CS101,student,active,2026-03-01T09:00:00Z,2026-06-01T17:00:00Z,2026-02-10T08:00:00Z\n",
            'broken.csv',
        );

        self::assertSame(422, $result['status'], $result['body']);
        self::assertSame('invalid_encoding', $result['json']['code']);
        self::assertStringContainsString('UTF-8', $result['json']['detail']);
        self::assertSame([], $this->previewFiles());
    }

    public function testMalformedCsvIsRejectedWithAUsefulMessage(): void
    {
        $result = $this->upload('contract/duplicate_header.csv');

        self::assertSame(422, $result['status'], $result['body']);
        self::assertSame('invalid_csv', $result['json']['code']);
        self::assertStringContainsString('more than once', $result['json']['detail']);

        $sha = hash_file('sha256', $this->fixture('contract/duplicate_header.csv'));
        self::assertFileDoesNotExist($this->uploadsPath($sha . '.csv'), 'A failed preview must not orphan its upload.');
    }

    public function testExpiredPreviewIsGoneAndTakesItsArtifactsWithIt(): void
    {
        $this->import('contract/seed.csv');
        $clock = $this->clock();
        $result = $this->upload('contract/seed.csv', clock: $clock);
        $id = $result['json']['preview_id'];
        $sha = hash_file('sha256', $this->fixture('contract/seed.csv'));

        self::assertFileExists($this->previewsPath($id . '.json'));
        self::assertFileExists($this->previewsPath($id . '.jsonl'));
        self::assertFileExists($this->uploadsPath($sha . '.csv'));

        $clock->advance(1801);

        $rows = $this->send($clock, 'GET', '/api/previews/' . $id . '/rows');
        self::assertSame(410, $rows['status'], $rows['body']);
        self::assertSame('preview_gone', $rows['json']['code']);

        $rejects = $this->send($clock, 'GET', '/api/previews/' . $id . '/rejects.csv');
        self::assertSame(410, $rejects['status']);
        self::assertSame('preview_gone', $rejects['json']['code']);

        self::assertFileDoesNotExist($this->previewsPath($id . '.json'));
        self::assertFileDoesNotExist($this->previewsPath($id . '.jsonl'));
        self::assertFileDoesNotExist($this->uploadsPath($sha . '.csv'));
    }

    public function testUnknownPreviewIsReportedAsGone(): void
    {
        $result = $this->send($this->clock(), 'GET', '/api/previews/' . str_repeat('a', 32) . '/rows');

        self::assertSame(410, $result['status'], $result['body']);
        self::assertSame('preview_gone', $result['json']['code']);
    }

    public function testMalformedPreviewIdentifierIsRejectedAsABadRequest(): void
    {
        $result = $this->send($this->clock(), 'GET', '/api/previews/not-a-preview/rows');

        self::assertSame(400, $result['status'], $result['body']);
        self::assertSame('invalid_preview_id', $result['json']['code']);
    }

    public function testPreviewsOfTheSameFileShareTheStoredUploadUntilTheLastOneExpires(): void
    {
        $this->import('contract/seed.csv');
        $clock = $this->clock();
        $first = $this->upload('contract/seed.csv', clock: $clock)['json']['preview_id'];
        $clock->advance(600);
        $second = $this->upload('contract/seed.csv', clock: $clock)['json']['preview_id'];
        $sha = hash_file('sha256', $this->fixture('contract/seed.csv'));

        self::assertNotSame($first, $second);
        self::assertFileExists($this->uploadsPath($sha . '.csv'));

        $clock->advance(1201);

        self::assertSame(410, $this->send($clock, 'GET', '/api/previews/' . $first . '/rows')['status']);
        self::assertFileExists(
            $this->uploadsPath($sha . '.csv'),
            'An upload still referenced by a live preview must survive another preview expiring.',
        );

        $clock->advance(600);

        self::assertSame(410, $this->send($clock, 'GET', '/api/previews/' . $second . '/rows')['status']);
        self::assertFileDoesNotExist($this->uploadsPath($sha . '.csv'));
    }

    public function testErrorsAreOneProblemEnvelopeAndNeverHtml(): void
    {
        $this->import('contract/seed.csv');
        $id = $this->upload('contract/seed.csv')['json']['preview_id'];
        $clock = $this->clock();

        $cases = [
            [$this->send($clock, 'GET', '/api/does-not-exist'), 404, 'not_found'],
            [$this->send($clock, 'POST', '/api/previews'), 400, 'missing_file'],
            [$this->send($clock, 'DELETE', '/api/previews/' . $id . '/rows'), 405, 'method_not_allowed'],
            [$this->rows($id, ['action' => 'explode']), 400, 'invalid_parameter'],
            [$this->rows($id, ['reason' => 'vibes']), 400, 'invalid_parameter'],
            [$this->rows($id, ['page' => '0']), 400, 'invalid_parameter'],
            [$this->rows($id, ['per_page' => '501']), 400, 'invalid_parameter'],
        ];

        foreach ($cases as [$result, $status, $code]) {
            self::assertSame($status, $result['status'], $result['body']);
            self::assertStringStartsWith(
                'application/problem+json',
                $result['headers']['Content-Type'][0],
                $result['body'],
            );
            self::assertSame('about:blank', $result['json']['type']);
            self::assertSame($code, $result['json']['code']);
            self::assertArrayHasKey('detail', $result['json']);
            self::assertStringNotContainsString('<html', strtolower($result['body']));
            self::assertStringNotContainsString('stack trace', strtolower($result['body']));
        }
    }

    public function testHealthReportsTheDatabaseState(): void
    {
        $result = $this->send($this->clock(), 'GET', '/health');

        self::assertSame(200, $result['status']);
        self::assertSame('application/json; charset=utf-8', $result['headers']['Content-Type'][0]);
        self::assertSame(['status' => 'ok'], $result['json']);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{status: int, headers: array<string, list<string>>, body: string, json: array<string, mixed>}
     */
    private function rows(string $id, array $query = []): array
    {
        return $this->send($this->clock(), 'GET', '/api/previews/' . $id . '/rows', $query);
    }

    /**
     * @return array{status: int, headers: array<string, list<string>>, body: string, json: array<string, mixed>}
     */
    private function upload(string $fixture, ?string $name = null, ?Clock $clock = null): array
    {
        $temporary = $this->temporaryCopy($this->fixture($fixture));

        return $this->send(
            $clock ?? $this->clock(),
            'POST',
            '/api/previews',
            upload: new UploadedFile(
                $temporary,
                $name ?? basename($fixture),
                'text/csv',
                (int) filesize($temporary),
            ),
        );
    }

    /**
     * @return array{status: int, headers: array<string, list<string>>, body: string, json: array<string, mixed>}
     */
    private function uploadBytes(string $contents, string $name): array
    {
        $temporary = tempnam(sys_get_temp_dir(), 'enrolment-upload-');
        self::assertIsString($temporary);
        file_put_contents($temporary, $contents);
        $this->temporaryFiles[] = $temporary;

        return $this->send(
            $this->clock(),
            'POST',
            '/api/previews',
            upload: new UploadedFile($temporary, $name, 'text/csv', (int) filesize($temporary)),
        );
    }

    /**
     * @param array<string, mixed> $query
     * @return array{status: int, headers: array<string, list<string>>, body: string, json: array<string, mixed>}
     */
    private function send(
        Clock $clock,
        string $method,
        string $uri,
        array $query = [],
        ?UploadedFile $upload = null,
    ): array {
        $app = AppFactory::create($this->config, $this->tempRoot, $clock);
        $request = (new ServerRequestFactory())->createServerRequest($method, $uri);

        if ($query !== []) {
            $request = $request->withQueryParams($query);
        }

        if ($upload !== null) {
            $request = $request->withUploadedFiles(['file' => $upload]);
        }

        $response = $app->handle($request);
        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        return [
            'status' => $response->getStatusCode(),
            'headers' => $response->getHeaders(),
            'body' => $body,
            'json' => is_array($decoded) ? $decoded : [],
        ];
    }

    private function clock(): object
    {
        return new class implements Clock {
            private DateTimeImmutable $now;

            public function __construct()
            {
                $this->now = new DateTimeImmutable('2026-12-14T00:00:00Z', new DateTimeZone('UTC'));
            }

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }

            public function advance(int $seconds): void
            {
                $this->now = $this->now->modify(sprintf('+%d seconds', $seconds));
            }
        };
    }

    private function config(int $ttlSeconds = 1800, int $maxUploadBytes = 64_000_000): Config
    {
        return new Config(
            dbHost: getenv('DB_HOST') ?: 'db',
            dbPort: (int) (getenv('DB_PORT') ?: '5432'),
            dbName: getenv('DB_NAME') ?: 'sync',
            dbUser: getenv('DB_USER') ?: 'sync',
            dbPassword: getenv('DB_PASSWORD') ?: 'sync',
            appTimezone: 'Pacific/Auckland',
            previewCacheDir: 'storage/previews',
            uploadDir: 'storage/uploads',
            previewTtlSeconds: $ttlSeconds,
            maxUploadBytes: $maxUploadBytes,
        );
    }

    private function temporaryCopy(string $path): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'enrolment-upload-');
        self::assertIsString($temporary);
        copy($path, $temporary);
        $this->temporaryFiles[] = $temporary;

        return $temporary;
    }

    private function previewsPath(string $name): string
    {
        return $this->tempRoot . '/storage/previews/' . $name;
    }

    private function uploadsPath(string $name): string
    {
        return $this->tempRoot . '/storage/uploads/' . $name;
    }

    /**
     * @return list<string>
     */
    private function previewFiles(): array
    {
        return glob($this->tempRoot . '/storage/previews/*') ?: [];
    }

    /**
     * @return list<list<string>>
     */
    private function csvRecords(string $body): array
    {
        $handle = fopen('php://temp', 'r+');
        self::assertIsResource($handle);
        fwrite($handle, $body);
        rewind($handle);
        $records = [];

        while (($record = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $records[] = $record;
        }

        fclose($handle);

        return $records;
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

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (glob($directory . '/*') ?: [] as $path) {
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
