<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\Classify\Action;
use App\Import\Classify\Reason;
use App\Import\Importer;
use App\Import\ImportException;
use App\Preview\PreviewBuilder;
use App\Preview\PreviewMeta;
use App\Preview\PreviewStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\Factory\StreamFactory;
use Throwable;

/**
 * Preview HTTP surface: upload, paged rows and the rejects download.
 *
 * File-level validation happens here, before the import core sees the bytes.
 * Row-level validation belongs to the shared validator, so a preview and a CLI
 * run over the same file always agree.
 */
final class PreviewController
{
    private const DEFAULT_PER_PAGE = 100;

    private const MAX_PER_PAGE = 500;

    public function __construct(
        private readonly PreviewStore $store,
        private readonly PreviewBuilder $builder,
        private readonly Importer $importer,
        private readonly int $maxUploadBytes,
    ) {
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $upload = $request->getUploadedFiles()['file'] ?? null;

        if (!$upload instanceof UploadedFileInterface) {
            throw new ProblemException(
                400,
                'missing_file',
                'Missing file',
                'Send a CSV file in the multipart field named "file".',
            );
        }

        $this->rejectUploadError($upload);

        $filename = $upload->getClientFilename() ?? '';

        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'csv') {
            throw new ProblemException(
                415,
                'unsupported_file_type',
                'Unsupported file type',
                'Only .csv files can be previewed.',
            );
        }

        $declaredLength = $request->getHeaderLine('Content-Length');

        if ($declaredLength !== '' && ctype_digit($declaredLength)
            && (int) $declaredLength > $this->maxUploadBytes + 1_048_576
        ) {
            throw $this->tooLarge();
        }

        $this->store->sweep();
        $temporary = $this->store->tempUploadPath();

        try {
            $upload->moveTo($temporary);
        } catch (Throwable) {
            throw new ProblemException(
                400,
                'upload_failed',
                'Upload failed',
                'The uploaded file could not be stored.',
            );
        }

        $size = @filesize($temporary);

        if ($size === false || $size === 0) {
            @unlink($temporary);

            throw new ProblemException(
                422,
                'invalid_csv',
                'Invalid CSV',
                'The uploaded file is empty.',
            );
        }

        if ($size > $this->maxUploadBytes) {
            @unlink($temporary);

            throw $this->tooLarge();
        }

        if (!$this->isUtf8($temporary)) {
            @unlink($temporary);

            throw new ProblemException(
                422,
                'invalid_encoding',
                'Invalid encoding',
                'The file is not valid UTF-8 text. Re-export it as UTF-8 and try again.',
            );
        }

        $sha256 = hash_file('sha256', $temporary);

        if ($sha256 === false) {
            @unlink($temporary);

            throw new ProblemException(
                500,
                'storage_error',
                'Storage error',
                'The uploaded file could not be read.',
            );
        }

        try {
            $meta = $this->builder->build($temporary, $filename, $sha256, $size);
        } catch (ImportException $exception) {
            throw new ProblemException(
                422,
                'invalid_csv',
                'Invalid CSV',
                $exception->getMessage(),
            );
        }

        return Json::write($response, 201, [
            'preview_id' => $meta->id,
            'filename' => $meta->filename,
            'summary' => $meta->summary,
            'expires_at' => $meta->expiresAtIso(),
        ]);
    }

    public function apply(ServerRequestInterface $request, ResponseInterface $response, array $arguments): ResponseInterface
    {
        $meta = $this->metaOrGone((string) ($arguments['id'] ?? ''));
        $path = $this->verifiedUploadPath($meta);

        $report = $this->importer->import($path);

        return Json::write($response, 200, [
            'preview_id' => $meta->id,
            'summary' => $report->summary(),
            'written' => $report->written,
        ]);
    }

    public function rows(ServerRequestInterface $request, ResponseInterface $response, array $arguments): ResponseInterface
    {
        $meta = $this->metaOrGone((string) ($arguments['id'] ?? ''));
        $query = $request->getQueryParams();

        $action = $this->optionalEnum($query, 'action', array_column(Action::cases(), 'value'));
        $reason = $this->optionalEnum($query, 'reason', array_column(Reason::cases(), 'value'));
        $search = $this->optionalString($query, 'q');
        $page = $this->positiveInteger($query, 'page', 1);
        $perPage = $this->positiveInteger($query, 'per_page', self::DEFAULT_PER_PAGE);

        if ($perPage > self::MAX_PER_PAGE) {
            throw new ProblemException(
                400,
                'invalid_parameter',
                'Invalid parameter',
                sprintf('per_page must be between 1 and %d.', self::MAX_PER_PAGE),
            );
        }

        $offset = ($page - 1) * $perPage;
        $total = 0;
        $rows = [];

        foreach ($this->store->rows($meta->id) as $row) {
            if ($action !== null && ($row['action'] ?? null) !== $action) {
                continue;
            }

            if ($reason !== null && ($row['reason'] ?? null) !== $reason) {
                continue;
            }

            if ($search !== null && !$this->matchesSearch($row, $search)) {
                continue;
            }

            $total++;

            if ($total > $offset && count($rows) < $perPage) {
                $rows[] = $this->present($row);
            }
        }

        return Json::write($response, 200, [
            'preview_id' => $meta->id,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
            'rows' => $rows,
        ]);
    }

    public function rejects(ServerRequestInterface $request, ResponseInterface $response, array $arguments): ResponseInterface
    {
        $meta = $this->metaOrGone((string) ($arguments['id'] ?? ''));
        $handle = tmpfile();

        if ($handle === false) {
            throw new ProblemException(
                500,
                'storage_error',
                'Storage error',
                'The rejects download could not be prepared.',
            );
        }

        fputcsv($handle, array_merge(['line', 'reason', 'detail'], $meta->header), ',', '"', '');

        foreach ($this->store->rows($meta->id) as $row) {
            $action = $row['action'] ?? null;

            if (!in_array($action, [Action::Skip->value, Action::Conflict->value], true)) {
                continue;
            }

            $raw = is_array($row['raw'] ?? null) ? $row['raw'] : [];
            $fields = [
                (string) ($row['line'] ?? ''),
                (string) ($row['reason'] ?? ''),
                (string) ($row['detail'] ?? ''),
            ];

            foreach ($meta->header as $index => $_) {
                $fields[] = (string) ($raw[$index] ?? '');
            }

            fputcsv($handle, $fields, ',', '"', '');
        }

        rewind($handle);
        $stream = (new StreamFactory())->createStreamFromResource($handle);

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader(
                'Content-Disposition',
                sprintf('attachment; filename="rejects-%s.csv"', $meta->id),
            )
            ->withHeader('X-Preview-Expires-At', $meta->expiresAtIso())
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($stream);
    }

    private function verifiedUploadPath(PreviewMeta $meta): string
    {
        $path = $this->store->uploadPath($meta->sha256);

        if (!is_file($path)) {
            throw new ProblemException(
                409,
                'preview_file_mismatch',
                'Preview file unavailable',
                'The uploaded file for this preview is gone. Upload the file again to create a new preview.',
            );
        }

        $actual = @hash_file('sha256', $path);

        if ($actual === false || !hash_equals($meta->sha256, $actual)) {
            throw new ProblemException(
                409,
                'preview_file_mismatch',
                'Preview file mismatch',
                'The stored upload no longer matches the file that was previewed. Upload it again.',
            );
        }

        return $path;
    }

    private function metaOrGone(string $id): PreviewMeta
    {
        if (!$this->store->isValidId($id)) {
            throw new ProblemException(
                400,
                'invalid_preview_id',
                'Invalid preview identifier',
                'A preview identifier is 32 lowercase hexadecimal characters.',
            );
        }

        $meta = $this->store->find($id);

        if ($meta === null) {
            throw new ProblemException(
                410,
                'preview_gone',
                'Preview gone',
                'This preview has expired or no longer exists. Upload the file again to create a new preview.',
            );
        }

        return $meta;
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string> $allowed
     */
    private function optionalEnum(array $query, string $name, array $allowed): ?string
    {
        if (!array_key_exists($name, $query) || $query[$name] === '') {
            return null;
        }

        if (!is_string($query[$name])) {
            throw $this->invalidParameter(sprintf('%s must be a single value.', $name));
        }

        $value = strtolower(trim($query[$name]));

        if (!in_array($value, $allowed, true)) {
            throw $this->invalidParameter(sprintf(
                '%s must be one of: %s.',
                $name,
                implode(', ', $allowed),
            ));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function optionalString(array $query, string $name): ?string
    {
        if (!array_key_exists($name, $query) || $query[$name] === '') {
            return null;
        }

        if (!is_string($query[$name])) {
            throw $this->invalidParameter(sprintf('%s must be a single value.', $name));
        }

        return trim($query[$name]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function positiveInteger(array $query, string $name, int $default): int
    {
        if (!array_key_exists($name, $query) || $query[$name] === '') {
            return $default;
        }

        if (!is_string($query[$name]) || !ctype_digit($query[$name]) || (int) $query[$name] < 1) {
            throw $this->invalidParameter(sprintf('%s must be a positive integer.', $name));
        }

        return (int) $query[$name];
    }

    private function invalidParameter(string $detail): ProblemException
    {
        return new ProblemException(400, 'invalid_parameter', 'Invalid parameter', $detail);
    }

    private function tooLarge(): ProblemException
    {
        return new ProblemException(
            413,
            'file_too_large',
            'File too large',
            sprintf('The file exceeds the %d byte upload limit.', $this->maxUploadBytes),
            ['max_bytes' => $this->maxUploadBytes],
        );
    }

    private function rejectUploadError(UploadedFileInterface $upload): void
    {
        $error = $upload->getError();

        if ($error === UPLOAD_ERR_OK) {
            return;
        }

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw $this->tooLarge();
        }

        throw new ProblemException(
            400,
            'upload_failed',
            'Upload failed',
            'The file could not be uploaded.',
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function matchesSearch(array $row, string $search): bool
    {
        $email = is_string($row['email'] ?? null) ? $row['email'] : '';
        $course = is_string($row['course_code'] ?? null) ? $row['course_code'] : '';

        return mb_stripos($email, $search, 0, 'UTF-8') !== false
            || mb_stripos($course, $search, 0, 'UTF-8') !== false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'line' => (int) ($row['line'] ?? 0),
            'action' => (string) ($row['action'] ?? ''),
            'reason' => (string) ($row['reason'] ?? ''),
            'detail' => (string) ($row['detail'] ?? ''),
            'warning' => $row['warning'] ?? null,
            'email' => (string) ($row['email'] ?? ''),
            'course_code' => (string) ($row['course_code'] ?? ''),
            'values' => is_array($row['values'] ?? null) ? $row['values'] : [],
        ];
    }

    /**
     * Streaming UTF-8 validation, including the rule that a NUL byte is not
     * valid text for PostgreSQL. No chunk-boundary false positives.
     */
    private function isUtf8(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $needed = 0;
            $minimum = 0x80;
            $maximum = 0xBF;

            while (!feof($handle)) {
                $chunk = fread($handle, 65536);

                if ($chunk === false) {
                    return false;
                }

                $length = strlen($chunk);

                for ($index = 0; $index < $length; $index++) {
                    $byte = ord($chunk[$index]);

                    if ($needed > 0) {
                        if ($byte < $minimum || $byte > $maximum) {
                            return false;
                        }

                        $needed--;
                        $minimum = 0x80;
                        $maximum = 0xBF;

                        continue;
                    }

                    if ($byte === 0x00) {
                        return false;
                    }

                    if ($byte <= 0x7F) {
                        continue;
                    }

                    if ($byte >= 0xC2 && $byte <= 0xDF) {
                        $needed = 1;

                        continue;
                    }

                    if ($byte === 0xE0) {
                        $needed = 2;
                        $minimum = 0xA0;

                        continue;
                    }

                    if (($byte >= 0xE1 && $byte <= 0xEC) || $byte === 0xEE || $byte === 0xEF) {
                        $needed = 2;

                        continue;
                    }

                    if ($byte === 0xED) {
                        $needed = 2;
                        $maximum = 0x9F;

                        continue;
                    }

                    if ($byte === 0xF0) {
                        $needed = 3;
                        $minimum = 0x90;

                        continue;
                    }

                    if ($byte >= 0xF1 && $byte <= 0xF3) {
                        $needed = 3;

                        continue;
                    }

                    if ($byte === 0xF4) {
                        $needed = 3;
                        $maximum = 0x8F;

                        continue;
                    }

                    return false;
                }
            }

            return $needed === 0;
        } finally {
            fclose($handle);
        }
    }
}
