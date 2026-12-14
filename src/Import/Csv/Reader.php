<?php

declare(strict_types=1);

namespace App\Import\Csv;

use App\Import\ImportException;
use Generator;

/**
 * Reads an enrolment CSV and yields raw rows keyed by canonical column name.
 *
 * The reader is deliberately forgiving about transport details (byte-order mark,
 * CRLF, header casing and spacing) and strict about meaning (required columns,
 * duplicated headers). Row-level meaning is the validator's job.
 */
final class Reader
{
    public const REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'status',
        'starts_at',
        'ends_at',
        'source_updated_at',
    ];

    private const COLUMN_ALIASES = [
        'course' => 'course_code',
        'courseid' => 'course_code',
        'course_id' => 'course_code',
        'first' => 'first_name',
        'firstname' => 'first_name',
        'last' => 'last_name',
        'lastname' => 'last_name',
        'surname' => 'last_name',
        'emailaddress' => 'email',
        'email_address' => 'email',
        'start' => 'starts_at',
        'start_date' => 'starts_at',
        'end' => 'ends_at',
        'end_date' => 'ends_at',
        'sourceupdatedat' => 'source_updated_at',
        'source_updated' => 'source_updated_at',
    ];

    /**
     * @return Generator<int, CsvRow>
     */
    public function read(string $path): Generator
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new ImportException(sprintf('Unable to open the file: %s', $path));
        }

        try {
            $headerLine = fgets($handle);

            if ($headerLine === false) {
                throw new ImportException('The file is empty: no header row found.');
            }

            $header = $this->headerParts($headerLine);
            $columnIndexes = $this->columnIndexes($header['canonical']);
            $line = 0;

            while (($record = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($this->isBlankRecord($record)) {
                    continue;
                }

                $line++;

                yield $line => $this->mapRecord($record, $columnIndexes, $header['source']);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The exporter's own header names, in source order.
     *
     * Preview rejects are written back with these names so the exporting team
     * receives the columns it sent.
     *
     * @return list<string>
     */
    public function header(string $path): array
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new ImportException(sprintf('Unable to open the file: %s', $path));
        }

        try {
            $headerLine = fgets($handle);

            if ($headerLine === false) {
                throw new ImportException('The file is empty: no header row found.');
            }

            return $this->headerParts($headerLine)['source'];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array{source: list<string>, canonical: list<string>}
     */
    private function headerParts(string $line): array
    {
        $line = rtrim($this->stripByteOrderMark($line), "\r\n");
        $headers = str_getcsv($line, ',', '"', '');
        $source = array_map(static fn (string $header): string => trim($header), $headers);
        $canonical = array_map(fn (string $header): string => $this->normaliseHeader($header), $source);

        return ['source' => $source, 'canonical' => $canonical];
    }

    private function stripByteOrderMark(string $line): string
    {
        return str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line;
    }

    private function normaliseHeader(string $header): string
    {
        $header = strtolower(trim($header));
        $header = preg_replace('/[^a-z0-9]+/', '_', $header) ?? $header;

        return trim($header, '_');
    }

    /**
     * @param list<string> $headers
     * @return array<string, int>
     */
    private function columnIndexes(array $headers): array
    {
        $indexes = [];

        foreach ($headers as $index => $header) {
            $header = self::COLUMN_ALIASES[$header] ?? $header;

            if ($header === '') {
                continue;
            }

            if (array_key_exists($header, $indexes)) {
                throw new ImportException(sprintf(
                    'The header row contains the column "%s" more than once.',
                    $header,
                ));
            }

            $indexes[$header] = $index;
        }

        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, array_keys($indexes)));

        if ($missing !== []) {
            throw new ImportException(sprintf(
                'The file is missing required column(s): %s.',
                implode(', ', $missing),
            ));
        }

        return $indexes;
    }

    /**
     * @param list<string|null> $record
     */
    private function isBlankRecord(array $record): bool
    {
        foreach ($record as $field) {
            if (trim((string) $field) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string|null> $record
     * @param array<string, int> $columnIndexes
     * @param list<string> $sourceHeaders
     */
    private function mapRecord(array $record, array $columnIndexes, array $sourceHeaders): CsvRow
    {
        $values = [];

        foreach (self::REQUIRED_COLUMNS as $column) {
            $values[$column] = trim((string) ($record[$columnIndexes[$column]] ?? ''));
        }

        $raw = [];

        foreach ($sourceHeaders as $index => $_) {
            $raw[] = (string) ($record[$index] ?? '');
        }

        return new CsvRow($values, $raw);
    }
}
