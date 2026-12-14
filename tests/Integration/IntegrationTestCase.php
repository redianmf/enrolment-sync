<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Database\Connection;
use App\Support\Config;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    protected PDO $pdo;

    protected string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->pdo = Connection::fromConfig(Config::fromEnvironment());
    }

    protected function truncateEnrolments(): void
    {
        $this->pdo->exec('TRUNCATE TABLE enrolments RESTART IDENTITY');
    }

    protected function fixture(string $name): string
    {
        return $this->root . '/fixtures/' . $name;
    }

    /**
     * Runs the CLI exactly as a user would, so the test exercises the seam
     * rather than calling internals.
     *
     * @param list<string> $arguments
     * @param array<string, string>|null $environment replaces the environment when given
     * @return array{exit: int, stdout: string, stderr: string}
     */
    protected function runCli(array $arguments, ?array $environment = null): array
    {
        $command = array_merge([PHP_BINARY, $this->root . '/bin/sync'], $arguments);
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $environment,
        );

        self::assertIsResource($process, 'Unable to start the CLI process.');

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exit = proc_close($process);

        return [
            'exit' => $exit,
            'stdout' => $stdout === false ? '' : $stdout,
            'stderr' => $stderr === false ? '' : $stderr,
        ];
    }
}
