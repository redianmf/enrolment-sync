<?php

declare(strict_types=1);

namespace App\Preview;

/**
 * The durable description of one preview, written after its rows.
 *
 * Timestamps are epoch seconds so expiry is integer arithmetic. The upload is
 * identified by its content hash, not its name, so apply can prove later that
 * the file it is about to classify is the file that was previewed.
 */
final readonly class PreviewMeta
{
    /**
     * @param list<string> $header the exporter's own column names, in source order
     * @param array{rows: int, actions: array<string, int>, rejected: int, warnings: int, deleted: int} $summary
     */
    public function __construct(
        public string $id,
        public string $filename,
        public string $sha256,
        public int $sizeBytes,
        public array $header,
        public array $summary,
        public int $createdAt,
        public int $expiresAt,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) $data['id'],
            filename: (string) $data['filename'],
            sha256: (string) $data['sha256'],
            sizeBytes: (int) $data['size_bytes'],
            header: array_values(array_map('strval', (array) $data['header'])),
            summary: (array) $data['summary'],
            createdAt: (int) $data['created_at'],
            expiresAt: (int) $data['expires_at'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'filename' => $this->filename,
            'sha256' => $this->sha256,
            'size_bytes' => $this->sizeBytes,
            'header' => $this->header,
            'summary' => $this->summary,
            'created_at' => $this->createdAt,
            'expires_at' => $this->expiresAt,
        ];
    }

    public function expiresAtIso(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $this->expiresAt);
    }
}
