<?php

declare(strict_types=1);

namespace App\Cli;

use App\Database\Connection;
use App\Database\PdoImportTransaction;
use App\Database\SchemaInstaller;
use App\Import\Classify\Action;
use App\Import\Classify\Reason;
use App\Import\Csv\Reader;
use App\Import\ImportException;
use App\Import\Importer;
use App\Import\ImportReport;
use App\Import\Resolve\InFileResolver;
use App\Import\Row\Normalizer;
use App\Import\Row\Validator;
use App\Repository\PdoEnrolmentRepository;
use App\Support\Config;
use DateTimeZone;
use PDO;
use PDOException;

final class Application
{
    public function __construct(private readonly string $rootDirectory)
    {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;

        try {
            return match ($command) {
                'create-schema' => $this->createSchema(),
                'import' => $this->import(array_slice($argv, 2)),
                'help', null => $this->usage(STDOUT, 0),
                default => $this->unknownCommand($command),
            };
        } catch (ImportException $exception) {
            fwrite(STDERR, $exception->getMessage() . PHP_EOL);

            return 1;
        } catch (PDOException $exception) {
            fwrite(STDERR, 'Database error: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        } catch (\Throwable $exception) {
            fwrite(STDERR, 'Unexpected error: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }
    }

    private function createSchema(): int
    {
        $installer = new SchemaInstaller($this->pdo(), $this->rootDirectory . '/db/schema.sql');
        $installer->install();

        fwrite(STDOUT, 'Schema is up to date.' . PHP_EOL);

        return 0;
    }

    /**
     * @param list<string> $arguments
     */
    private function import(array $arguments): int
    {
        $options = $this->parseImportOptions($arguments);

        if ($options === null) {
            return 2;
        }

        $path = $options['file'];

        if (!is_file($path)) {
            throw new ImportException(sprintf('The file does not exist: %s', $path));
        }

        if (!is_readable($path)) {
            throw new ImportException(sprintf('The file is not readable: %s', $path));
        }

        $validator = new Validator(
            new Normalizer(new DateTimeZone(Config::fromEnvironment()->appTimezone)),
        );

        $pdo = $this->pdo();

        $importer = new Importer(
            new Reader(),
            $validator,
            new InFileResolver($validator),
            new PdoEnrolmentRepository($pdo),
            new PdoImportTransaction($pdo),
        );

        try {
            $report = $importer->import($path, $options['dryRun']);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '42P01') {
                throw new ImportException(
                    'The database schema is missing. Run: php bin/sync create-schema',
                );
            }

            throw $exception;
        }

        if ($options['format'] === 'json') {
            $this->renderJson($report);
        } else {
            $this->renderReport($report, $options['dryRun']);
        }

        return 0;
    }

    private function renderJson(ImportReport $report): void
    {
        $rows = [];

        foreach ($report->classifications() as $classification) {
            $rows[] = [
                'line' => $classification['line'],
                'action' => $classification['action']->value,
                'reason' => $classification['reason']->value,
            ];
        }

        fwrite(STDOUT, json_encode(
            ['rows' => $rows],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . PHP_EOL);
    }

    private function renderReport(ImportReport $report, bool $dryRun): void
    {
        fwrite(STDOUT, sprintf('Rows read: %d%s', $report->rows, PHP_EOL));
        fwrite(STDOUT, sprintf(
            'Rows written: %d%s',
            $report->written,
            $dryRun ? ' (dry run, nothing written)' . PHP_EOL : PHP_EOL,
        ));
        fwrite(STDOUT, sprintf('Rows created: %d%s', $report->created, PHP_EOL));
        fwrite(STDOUT, sprintf('Rows updated: %d%s', $report->updated, PHP_EOL));
        fwrite(STDOUT, sprintf('Rows unchanged: %d%s', $report->unchanged, PHP_EOL));
        fwrite(STDOUT, sprintf('Rows deleted: %d%s', $report->deleted, PHP_EOL));
        fwrite(STDOUT, sprintf('Rows rejected: %d%s', $report->rejected(), PHP_EOL));

        foreach ($report->rejects as $reject) {
            $this->renderClassification($reject);
        }

        fwrite(STDOUT, sprintf('Rows skipped: %d%s', $report->skipped(), PHP_EOL));

        foreach ($report->skips as $skip) {
            $this->renderClassification($skip);
        }

        fwrite(STDOUT, sprintf('Rows conflicted: %d%s', $report->conflicted(), PHP_EOL));

        foreach ($report->conflicts as $conflict) {
            $this->renderClassification($conflict);
        }

        if ($report->warnings === []) {
            return;
        }

        fwrite(STDOUT, sprintf('Warnings: %d%s', $report->warned(), PHP_EOL));

        foreach ($report->warnings as $warning) {
            fwrite(STDOUT, sprintf(
                '  line %d: %s%s',
                $warning['line'],
                $warning['detail'],
                PHP_EOL,
            ));
        }
    }

    /**
     * @param array{line: int, action: Action, reason: Reason, detail: string} $classification
     */
    private function renderClassification(array $classification): void
    {
        fwrite(STDOUT, sprintf(
            '  line %d: %s (%s)%s',
            $classification['line'],
            $classification['reason']->value,
            $classification['detail'],
            PHP_EOL,
        ));
    }

    /**
     * @param list<string> $arguments
     * @return array{file: string, dryRun: bool, format: string}|null
     */
    private function parseImportOptions(array $arguments): ?array
    {
        $file = null;
        $dryRun = false;
        $format = 'text';

        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];

            if ($argument === '--dry-run') {
                $dryRun = true;
                continue;
            }

            if ($argument === '--format') {
                $format = $arguments[++$index] ?? '';

                if (!$this->isFormat($format)) {
                    $this->unknownFormat($format);

                    return null;
                }

                continue;
            }

            if (str_starts_with($argument, '--format=')) {
                $format = substr($argument, strlen('--format='));

                if (!$this->isFormat($format)) {
                    $this->unknownFormat($format);

                    return null;
                }

                continue;
            }

            if ($argument === '--file') {
                $file = $arguments[$index + 1] ?? null;
                $index++;
                continue;
            }

            if (str_starts_with($argument, '--file=')) {
                $file = substr($argument, strlen('--file='));
                continue;
            }

            fwrite(STDERR, sprintf('Unknown option: %s%s', $argument, PHP_EOL));
            $this->usage(STDERR, 2);

            return null;
        }

        if ($file === null || $file === '') {
            fwrite(STDERR, 'The --file option is required.' . PHP_EOL);
            $this->usage(STDERR, 2);

            return null;
        }

        return ['file' => $file, 'dryRun' => $dryRun, 'format' => $format];
    }

    private function isFormat(string $format): bool
    {
        return in_array($format, ['json', 'text'], true);
    }

    private function unknownFormat(string $format): void
    {
        fwrite(STDERR, sprintf("Unknown format: %s (expected json or text)%s", $format, PHP_EOL));
        $this->usage(STDERR, 2);
    }

    private function unknownCommand(string $command): int
    {
        fwrite(STDERR, sprintf('Unknown command: %s%s', $command, PHP_EOL));

        return $this->usage(STDERR, 2);
    }

    /**
     * @param resource $stream
     */
    private function usage($stream, int $exitCode): int
    {
        fwrite($stream, <<<TEXT
            Usage:
              php bin/sync create-schema
              php bin/sync import --file <csv> [--dry-run] [--format=json|text]

            TEXT);

        return $exitCode;
    }

    private function pdo(): PDO
    {
        return Connection::fromConfig(Config::fromEnvironment());
    }
}
