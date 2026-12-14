<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Import\ImportException;
use App\Import\Importer;
use App\Preview\PreviewBuilder;
use App\Preview\PreviewStore;
use App\Support\Utf8TextValidator;
use DomainException;
use Throwable;

/**
 * The two MCP tools over the shared import core.
 *
 * preview_import stages a copy of the caller's file into the same
 * content-addressed upload store the HTTP surface uses (the caller's file is
 * never moved), classifies it as a dry run, and issues a single-use token
 * bound to the file hash and expiry. apply_import verifies that token,
 * proves the supplied path is still the previewed file, reserves the token
 * as spent, and only then imports — recomputing under the database lock from
 * the stored upload. Every refusal is a clear, catchable message; the server
 * itself never terminates on a tool failure.
 */
final class ImportTools
{
    public function __construct(
        private readonly Importer $importer,
        private readonly PreviewBuilder $builder,
        private readonly PreviewStore $store,
        private readonly TokenService $tokens,
        private readonly int $maxUploadBytes,
    ) {
    }

    /**
     * @return array{preview_id: string, filename: string, summary: array<string, mixed>, expires_at: string, token: string}
     */
    public function preview(string $path): array
    {
        $this->requireConfiguredKey();
        $this->store->sweep();

        if (!is_file($path)) {
            throw new DomainException(sprintf('The file does not exist: %s', $path));
        }

        if (!is_readable($path)) {
            throw new DomainException(sprintf('The file is not readable: %s', $path));
        }

        $size = @filesize($path);

        if ($size === false || $size === 0) {
            throw new DomainException('The file is empty.');
        }

        if ($size > $this->maxUploadBytes) {
            throw new DomainException(sprintf(
                'The file exceeds the %d byte limit.',
                $this->maxUploadBytes,
            ));
        }

        $temporary = $this->store->tempUploadPath();

        if (!@copy($path, $temporary)) {
            throw new DomainException('The file could not be staged for preview.');
        }

        try {
            if (!Utf8TextValidator::isValidFile($temporary)) {
                throw new DomainException(
                    'The file is not valid UTF-8 text. Re-export it as UTF-8 and try again.',
                );
            }

            $sha256 = hash_file('sha256', $temporary);

            if ($sha256 === false) {
                throw new DomainException('The file could not be read.');
            }

            try {
                $meta = $this->builder->build($temporary, basename($path), $sha256, $size);
            } catch (ImportException $exception) {
                throw new DomainException($exception->getMessage());
            }
        } catch (Throwable $exception) {
            if (is_file($temporary)) {
                @unlink($temporary);
            }

            throw $exception;
        }

        return [
            'preview_id' => $meta->id,
            'filename' => $meta->filename,
            'summary' => $meta->summary,
            'expires_at' => $meta->expiresAtIso(),
            'token' => $this->tokens->issue($meta->sha256, $meta->id),
        ];
    }

    /**
     * @return array{preview_id: string, summary: array<string, mixed>, written: int}
     */
    public function apply(string $path, string $token): array
    {
        $this->requireConfiguredKey();
        $payload = $this->tokens->verify($token);

        if (!is_file($path)) {
            throw new DomainException(sprintf('The file does not exist: %s', $path));
        }

        $actualSha256 = @hash_file('sha256', $path);

        if ($actualSha256 === false) {
            throw new DomainException('The file could not be read.');
        }

        if (!hash_equals($payload['sha256'], $actualSha256)) {
            throw new DomainException(
                'The token was issued for a different file. Preview this file first with preview_import.',
            );
        }

        $meta = $this->store->find($payload['preview_id']);

        if ($meta === null) {
            throw new DomainException(
                'This preview has expired or no longer exists. Preview the file again to get a new token.',
            );
        }

        if (!hash_equals($payload['sha256'], $meta->sha256)) {
            throw new DomainException(
                'The token does not match this preview. Preview the file again to get a new token.',
            );
        }

        $uploadPath = $this->store->uploadPath($meta->sha256);
        $storedSha256 = is_file($uploadPath) ? @hash_file('sha256', $uploadPath) : false;

        if ($storedSha256 === false || !hash_equals($meta->sha256, $storedSha256)) {
            throw new DomainException(
                'The stored upload for this preview no longer matches the previewed file. Preview the file again.',
            );
        }

        if (!$this->tokens->reserve($payload['jti'], $payload['exp'])) {
            throw new DomainException(
                'This token has already been used. Preview the file again for a new token.',
            );
        }

        $report = $this->importer->import($uploadPath);

        return [
            'preview_id' => $meta->id,
            'summary' => $report->summary(),
            'written' => $report->written,
        ];
    }

    private function requireConfiguredKey(): void
    {
        if (!$this->tokens->isConfigured()) {
            throw new DomainException(
                'APP_KEY is not configured. Set the APP_KEY environment variable before using the MCP tools.',
            );
        }
    }
}
