<?php

declare(strict_types=1);

namespace App\Preview;

use App\Support\Clock;
use Generator;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * File-backed preview cache.
 *
 * One JSON metadata file and one JSONL row file per preview. Reading is always
 * streaming, so paging and filtering a large preview does not load it into
 * memory. Expiry deletes the metadata, the rows and — once no other live
 * preview references it — the uploaded file.
 */
final class PreviewStore
{
    public function __construct(
        private readonly string $previewsDirectory,
        private readonly string $uploadsDirectory,
        private readonly Clock $clock,
        private readonly int $ttlSeconds,
    ) {
        $this->ensureDirectory($this->previewsDirectory);
        $this->ensureDirectory($this->uploadsDirectory);
    }

    public function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function isValidId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $id) === 1;
    }

    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }

    public function tempUploadPath(): string
    {
        return $this->uploadsDirectory . '/' . bin2hex(random_bytes(8)) . '.upload.partial';
    }

    public function uploadPath(string $sha256): string
    {
        return $this->uploadsDirectory . '/' . $sha256 . '.csv';
    }

    /**
     * Moves the upload into content-addressed storage. A file already stored
     * under the same hash is shared rather than overwritten.
     */
    public function commitUpload(string $tempPath, string $sha256): string
    {
        $destination = $this->uploadPath($sha256);

        if (is_file($destination)) {
            @unlink($tempPath);

            return $destination;
        }

        if (@rename($tempPath, $destination)) {
            return $destination;
        }

        if (!@copy($tempPath, $destination)) {
            @unlink($tempPath);

            throw new RuntimeException('Unable to store the uploaded file.');
        }

        @unlink($tempPath);

        return $destination;
    }

    /**
     * @return resource
     */
    public function openRowsWriter(string $id): mixed
    {
        $handle = @fopen($this->partialRowsPath($id), 'wb');

        if ($handle === false) {
            throw new RuntimeException('Unable to create the preview cache.');
        }

        return $handle;
    }

    public function commit(string $id, PreviewMeta $meta): void
    {
        if (!@rename($this->partialRowsPath($id), $this->rowsPath($id))) {
            throw new RuntimeException('Unable to finalise the preview cache.');
        }

        $metaPath = $this->metaPath($id);
        $temporary = $metaPath . '.tmp';
        $json = json_encode(
            $meta->toArray(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        if (@file_put_contents($temporary, $json) === false || !@rename($temporary, $metaPath)) {
            @unlink($temporary);

            throw new RuntimeException('Unable to write the preview metadata.');
        }
    }

    public function abort(string $id, ?string $uploadPath = null): void
    {
        @unlink($this->partialRowsPath($id));
        @unlink($this->rowsPath($id));
        @unlink($this->metaPath($id));

        if ($uploadPath !== null) {
            $this->deleteUploadIfUnreferenced(basename($uploadPath, '.csv'), $id);
        }
    }

    /**
     * Returns null when the identifier is unknown, malformed or expired. An
     * expired preview is removed on the way out.
     */
    public function find(string $id): ?PreviewMeta
    {
        $meta = $this->readMeta($id);

        if ($meta === null) {
            return null;
        }

        if ($meta->expiresAt <= $this->clock->now()->getTimestamp()) {
            $this->delete($id, $meta);

            return null;
        }

        return $meta;
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(string $id): Generator
    {
        $handle = @fopen($this->rowsPath($id), 'rb');

        if ($handle === false) {
            return;
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                try {
                    $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    continue;
                }

                if (is_array($row)) {
                    yield $row;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    public function delete(string $id, ?PreviewMeta $meta = null): void
    {
        $meta ??= $this->readMeta($id);

        @unlink($this->rowsPath($id));
        @unlink($this->partialRowsPath($id));
        @unlink($this->metaPath($id));

        if ($meta !== null) {
            $this->deleteUploadIfUnreferenced($meta->sha256, $id);
        }
    }

    /**
     * Removes previews whose lifetime has elapsed, plus caches and uploads
     * left behind by an interrupted write. Called before each new preview.
     */
    public function sweep(): void
    {
        $now = $this->clock->now()->getTimestamp();

        foreach (glob($this->previewsDirectory . '/*.json') ?: [] as $path) {
            $id = basename($path, '.json');
            $meta = $this->readMeta($id);

            if ($meta === null) {
                @unlink($path);

                continue;
            }

            if ($meta->expiresAt <= $now) {
                $this->delete($id, $meta);
            }
        }

        $this->sweepOrphans($now);
    }

    private function sweepOrphans(int $now): void
    {
        $liveHashes = [];

        foreach (glob($this->previewsDirectory . '/*.json') ?: [] as $path) {
            $meta = $this->readMeta(basename($path, '.json'));

            if ($meta !== null && $meta->expiresAt > $now) {
                $liveHashes[$meta->sha256] = true;
            }
        }

        foreach (glob($this->uploadsDirectory . '/*') ?: [] as $path) {
            if (!is_file($path)) {
                continue;
            }

            $name = basename($path);
            $hash = str_ends_with($name, '.csv') ? substr($name, 0, -4) : null;
            $modified = @filemtime($path);

            if (($hash === null || !isset($liveHashes[$hash]))
                && $modified !== false
                && $modified < $now - max(60, $this->ttlSeconds)
            ) {
                @unlink($path);
            }
        }

        foreach (glob($this->previewsDirectory . '/*.jsonl*') ?: [] as $path) {
            $modified = @filemtime($path);

            if ($modified !== false && $modified < $now - max(60, $this->ttlSeconds)) {
                $id = explode('.', basename($path), 2)[0];

                if ($this->readMeta($id) === null) {
                    @unlink($path);
                }
            }
        }
    }

    private function deleteUploadIfUnreferenced(string $sha256, string $exceptId): void
    {
        $now = $this->clock->now()->getTimestamp();

        foreach (glob($this->previewsDirectory . '/*.json') ?: [] as $path) {
            $otherId = basename($path, '.json');

            if ($otherId === $exceptId) {
                continue;
            }

            $other = $this->readMeta($otherId);

            if ($other !== null && $other->sha256 === $sha256 && $other->expiresAt > $now) {
                return;
            }
        }

        @unlink($this->uploadPath($sha256));
    }

    private function readMeta(string $id): ?PreviewMeta
    {
        if (!$this->isValidId($id)) {
            return null;
        }

        $path = $this->metaPath($id);

        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        try {
            return PreviewMeta::fromArray($data);
        } catch (Throwable) {
            return null;
        }
    }

    private function metaPath(string $id): string
    {
        return $this->previewsDirectory . '/' . $id . '.json';
    }

    private function rowsPath(string $id): string
    {
        return $this->previewsDirectory . '/' . $id . '.jsonl';
    }

    private function partialRowsPath(string $id): string
    {
        return $this->previewsDirectory . '/' . $id . '.jsonl.partial';
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create the storage directory: %s', $directory));
        }
    }
}
