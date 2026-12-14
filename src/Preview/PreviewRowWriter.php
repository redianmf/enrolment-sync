<?php

declare(strict_types=1);

namespace App\Preview;

use App\Import\ClassifiedRow;
use App\Import\Classify\Action;
use App\Import\ImportObserver;
use RuntimeException;

/**
 * Streams each classified row to a JSONL cache file.
 *
 * Accepted rows are enough for the preview table; only skipped and conflicted
 * rows also carry the source record, because only those are offered as the
 * rejects download. Nothing is accumulated in memory.
 */
final class PreviewRowWriter implements ImportObserver
{
    /**
     * @param resource $handle
     */
    public function __construct(private readonly mixed $handle)
    {
    }

    public function row(ClassifiedRow $row): void
    {
        $entry = [
            'line' => $row->line,
            'action' => $row->action->value,
            'reason' => $row->reason->value,
            'detail' => $row->detail,
            'warning' => $row->warning,
            'email' => $row->source->values['email'],
            'course_code' => $row->source->values['course_code'],
            'values' => $row->source->values,
        ];

        if ($row->action === Action::Skip || $row->action === Action::Conflict) {
            $entry['raw'] = $row->source->raw;
        }

        $encoded = json_encode(
            $entry,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        if (fwrite($this->handle, $encoded . "\n") === false) {
            throw new RuntimeException('Unable to write the preview cache.');
        }
    }
}
