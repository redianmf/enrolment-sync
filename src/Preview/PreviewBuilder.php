<?php

declare(strict_types=1);

namespace App\Preview;

use App\Import\Csv\Reader;
use App\Import\Importer;
use App\Import\ImportReport;
use App\Support\Clock;
use Throwable;

/**
 * Turns an uploaded file into a durable preview.
 *
 * Classification is the normal importer in dry-run mode, observed and written
 * straight to the cache. Nothing is applied, so a preview can never mutate the
 * database; the uploaded file is retained because the later apply must prove
 * it is classifying the same bytes.
 */
final class PreviewBuilder
{
    public function __construct(
        private readonly Importer $importer,
        private readonly Reader $reader,
        private readonly PreviewStore $store,
        private readonly Clock $clock,
    ) {
    }

    public function build(string $tempPath, string $filename, string $sha256, int $sizeBytes): PreviewMeta
    {
        $id = $this->store->newId();
        $uploadPath = null;
        $handle = null;

        try {
            $uploadPath = $this->store->commitUpload($tempPath, $sha256);
            $handle = $this->store->openRowsWriter($id);

            $report = $this->importer->import($uploadPath, true, new PreviewRowWriter($handle));
            fclose($handle);
            $handle = null;

            $now = $this->clock->now()->getTimestamp();
            $meta = new PreviewMeta(
                id: $id,
                filename: $filename,
                sha256: $sha256,
                sizeBytes: $sizeBytes,
                header: $this->reader->header($uploadPath),
                summary: $this->summary($report),
                createdAt: $now,
                expiresAt: $now + $this->store->ttlSeconds(),
            );

            $this->store->commit($id, $meta);

            return $meta;
        } catch (Throwable $exception) {
            if (is_resource($handle)) {
                @fclose($handle);
            }

            $this->store->abort($id, $uploadPath);

            throw $exception;
        }
    }

    /**
     * @return array{rows: int, actions: array<string, int>, rejected: int, warnings: int, deleted: int}
     */
    private function summary(ImportReport $report): array
    {
        return [
            'rows' => $report->rows,
            'actions' => $report->actionCounts(),
            'rejected' => $report->rejected(),
            'warnings' => $report->warned(),
            'deleted' => $report->deleted,
        ];
    }
}
