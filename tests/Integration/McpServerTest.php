<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Mcp\ServerFactory;
use App\Support\Clock;
use App\Support\Config;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The MCP stdio surface, driven through its JSON-RPC transport.
 *
 * Requests are newline-delimited JSON-RPC fed to the server's input stream;
 * responses are read back from its output stream. The database, preview
 * store and token registry are the real ones (in a temporary root), so
 * token binding, expiry, single-use refusal and apply recomputation are
 * proven against PostgreSQL, not against mocks of it.
 */
final class McpServerTest extends IntegrationTestCase
{
    private string $tempRoot;

    private Config $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->truncateEnrolments();
        $this->tempRoot = sys_get_temp_dir() . '/enrolment-mcp-' . bin2hex(random_bytes(6));

        if (!mkdir($this->tempRoot, 0775, true) && !is_dir($this->tempRoot)) {
            self::fail('Unable to create the temporary MCP root.');
        }

        $this->config = new Config(
            dbHost: getenv('DB_HOST') ?: 'db',
            dbPort: (int) (getenv('DB_PORT') ?: '5432'),
            dbName: getenv('DB_NAME') ?: 'sync',
            dbUser: getenv('DB_USER') ?: 'sync',
            dbPassword: getenv('DB_PASSWORD') ?: 'sync',
            appTimezone: 'Pacific/Auckland',
            previewCacheDir: 'storage/previews',
            uploadDir: 'storage/uploads',
            mcpStateDir: 'storage/mcp',
            appKey: 'test-app-key-not-a-production-secret',
            previewTtlSeconds: 1800,
            maxUploadBytes: 64_000_000,
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempRoot);
    }

    public function testHandshakeCompletesAndListsBothToolsWithSchemas(): void
    {
        $responses = $this->serve([
            $this->request(1, 'initialize', [
                'protocolVersion' => '2024-11-05',
                'capabilities' => [],
                'clientInfo' => ['name' => 'test-client', 'version' => '1.0'],
            ]),
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            $this->request(2, 'tools/list'),
        ], $this->clock());

        self::assertCount(2, $responses, 'A notification must not produce a response.');

        $initialize = $responses[0];
        self::assertSame(1, $initialize['id']);
        self::assertSame('2024-11-05', $initialize['result']['protocolVersion']);
        self::assertArrayHasKey('tools', $initialize['result']['capabilities']);
        self::assertSame('enrolment-sync', $initialize['result']['serverInfo']['name']);

        $tools = $responses[1]['result']['tools'];
        self::assertSame(
            ['preview_import', 'apply_import'],
            array_column($tools, 'name'),
        );

        $byName = array_column($tools, null, 'name');
        self::assertSame(['path'], $byName['preview_import']['inputSchema']['required']);
        self::assertSame('string', $byName['preview_import']['inputSchema']['properties']['path']['type']);
        self::assertSame(['path', 'token'], $byName['apply_import']['inputSchema']['required']);
        self::assertSame('string', $byName['apply_import']['inputSchema']['properties']['token']['type']);
    }

    public function testPreviewIssuesABoundTokenAndApplyReportsTheCliCounts(): void
    {
        $this->import('contract/seed.csv');
        $path = $this->fixture('contract/all_reasons.csv');
        $hashBefore = hash_file('sha256', $path);

        $preview = $this->toolText($this->serve([
            $this->call(1, 'preview_import', ['path' => $path]),
        ], $this->clock())[0]);

        self::assertSame($hashBefore, hash_file('sha256', $path), 'Previewing must not move or modify the caller file.');
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $preview['preview_id']);
        self::assertNotEmpty($preview['token']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $preview['expires_at']);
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
        ], $preview['summary']);

        $applied = $this->toolText($this->serve([
            $this->call(1, 'apply_import', ['path' => $path, 'token' => $preview['token']]),
        ], $this->clock())[0]);

        self::assertSame($preview['summary'], $applied['summary']);
        self::assertSame(3, $applied['written']);
        self::assertSame(4, $this->storedCount());
    }

    public function testApplyRefusalsAreClearAndDoNotTerminateTheServer(): void
    {
        $this->import('contract/seed.csv');
        $path = $this->fixture('contract/all_reasons.csv');
        $otherPath = $this->fixture('contract/seed.csv');

        $responses = $this->serve([
            $this->call(1, 'apply_import', ['path' => $path]),
            $this->call(2, 'preview_import', ['path' => $path]),
            $this->call(3, 'no_such_tool', []),
            $this->call(4, 'preview_import', ['path' => '/definitely/not/here.csv']),
        ], $this->clock());

        self::assertToolError($responses[0], 'A token is required');

        $token = $this->toolText($responses[1])['token'];
        self::assertToolError($responses[2], 'Unknown tool');
        self::assertToolError($responses[3], 'does not exist');

        $responses = $this->serve([
            $this->call(1, 'apply_import', ['path' => $otherPath, 'token' => $token]),
            $this->call(2, 'apply_import', ['path' => $path, 'token' => $token]),
            $this->call(3, 'apply_import', ['path' => $path, 'token' => $token]),
            $this->call(4, 'apply_import', ['path' => $path, 'token' => $this->tampered($token)]),
            $this->call(5, 'preview_import', ['path' => $path]),
        ], $this->clock());

        self::assertToolError($responses[0], 'issued for a different file');
        self::assertSame(3, $this->toolText($responses[1])['written']);
        self::assertToolError($responses[2], 'already been used');
        self::assertToolError($responses[3], 'signature is invalid');

        $again = $this->toolText($responses[4]);
        self::assertNotEmpty($again['token'], 'The server must still serve after refusals.');

        $secondApply = $this->toolText($this->serve([
            $this->call(1, 'apply_import', ['path' => $path, 'token' => $again['token']]),
        ], $this->clock())[0]);

        self::assertSame(0, $secondApply['written']);
        self::assertSame(4, $this->storedCount());
    }

    public function testExpiredTokenIsRefused(): void
    {
        $this->import('contract/seed.csv');
        $path = $this->fixture('contract/all_reasons.csv');
        $clock = $this->clock();

        $preview = $this->toolText($this->serve([
            $this->call(1, 'preview_import', ['path' => $path]),
        ], $clock)[0]);

        $clock->advance(1801);

        $response = $this->serve([
            $this->call(1, 'apply_import', ['path' => $path, 'token' => $preview['token']]),
        ], $clock)[0];

        self::assertToolError($response, 'token has expired');
        self::assertSame(2, $this->storedCount(), 'An expired token must not write anything.');
    }

    public function testMalformedLineIsAProtocolErrorAndTheServerContinues(): void
    {
        $responses = $this->serve([
            'this is not json',
            $this->request(7, 'initialize', ['protocolVersion' => '2024-11-05']),
        ], $this->clock());

        self::assertCount(2, $responses);
        self::assertNull($responses[0]['id']);
        self::assertSame(-32700, $responses[0]['error']['code']);
        self::assertSame(7, $responses[1]['id']);
        self::assertSame('enrolment-sync', $responses[1]['result']['serverInfo']['name']);
    }

    /**
     * @param list<array<string, mixed>|string> $lines
     * @return list<array<string, mixed>>
     */
    private function serve(array $lines, object $clock): array
    {
        self::assertInstanceOf(Clock::class, $clock);
        $server = ServerFactory::create($this->config, $this->tempRoot, $clock);

        $input = fopen('php://temp', 'r+');
        self::assertIsResource($input);

        foreach ($lines as $line) {
            fwrite($input, (is_string($line) ? $line : json_encode($line, JSON_THROW_ON_ERROR)) . "\n");
        }

        rewind($input);
        $output = fopen('php://temp', 'r+');
        self::assertIsResource($output);

        $server->run($input, $output);

        rewind($output);
        $responses = [];

        while (($line = fgets($output)) !== false) {
            $line = trim($line);

            if ($line !== '') {
                $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($decoded, $line);
                $responses[] = $decoded;
            }
        }

        return $responses;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(int $id, string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(int $id, string $tool, array $arguments): array
    {
        return $this->request($id, 'tools/call', ['name' => $tool, 'arguments' => $arguments]);
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function toolText(array $response): array
    {
        self::assertSame(false, $response['result']['isError'] ?? null, json_encode($response));
        $text = $response['result']['content'][0]['text'];
        self::assertIsString($text);

        $decoded = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded, $text);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $response
     */
    private static function assertToolError(array $response, string $needle): void
    {
        self::assertSame(true, $response['result']['isError'] ?? null, json_encode($response));
        self::assertStringContainsString($needle, $response['result']['content'][0]['text']);
    }

    private function tampered(string $token): string
    {
        [$payload, $signature] = explode('.', $token, 2);
        $flip = $signature[0] === 'A' ? 'B' : 'A';

        return $payload . '.' . $flip . substr($signature, 1);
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

    private function storedCount(): int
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
