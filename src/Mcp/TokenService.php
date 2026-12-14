<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Support\Clock;
use DomainException;
use RuntimeException;

/**
 * Stateless HMAC preview tokens with a single-use registry.
 *
 * A token is `base64url(payload).base64url(hmac)` where the payload binds
 * the file's SHA-256, the preview identifier, an expiry and a random nonce
 * (jti). Signature and expiry can be verified anywhere (and survive
 * restarts), but "used once" cannot be stateless, so consumed nonces are
 * appended to a small JSONL registry under the state directory and checked
 * before every apply. The registry is held under an exclusive lock while a
 * nonce is reserved, so two servers cannot spend the same token twice.
 */
final class TokenService
{
    public function __construct(
        private readonly string $secret,
        private readonly string $stateDirectory,
        private readonly Clock $clock,
        private readonly int $ttlSeconds,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->secret !== '';
    }

    public function issue(string $sha256, string $previewId): string
    {
        $payload = [
            'v' => 1,
            'sha256' => $sha256,
            'preview_id' => $previewId,
            'exp' => $this->clock->now()->getTimestamp() + $this->ttlSeconds,
            'jti' => bin2hex(random_bytes(16)),
        ];

        $encoded = self::base64UrlEncode(json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));

        return $encoded . '.' . self::base64UrlEncode(
            hash_hmac('sha256', $encoded, $this->secret, true),
        );
    }

    /**
     * @return array{sha256: string, preview_id: string, exp: int, jti: string}
     */
    public function verify(string $token): array
    {
        if (trim($token) === '') {
            throw new DomainException(
                'A token is required to apply an import. Preview the file first with preview_import.',
            );
        }

        $parts = explode('.', trim($token));

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new DomainException('The token is malformed. Preview the file again to get a new token.');
        }

        [$encoded, $signature] = $parts;
        $expected = self::base64UrlEncode(hash_hmac('sha256', $encoded, $this->secret, true));

        if (!hash_equals($expected, $signature)) {
            throw new DomainException('The token signature is invalid. Preview the file again to get a new token.');
        }

        $json = self::base64UrlDecode($encoded);
        $payload = $json === null ? null : json_decode($json, true);

        if (
            !is_array($payload)
            || !is_string($payload['sha256'] ?? null)
            || !is_string($payload['preview_id'] ?? null)
            || !is_int($payload['exp'] ?? null)
            || !is_string($payload['jti'] ?? null)
        ) {
            throw new DomainException('The token is malformed. Preview the file again to get a new token.');
        }

        if ($payload['exp'] <= $this->clock->now()->getTimestamp()) {
            throw new DomainException('The token has expired. Preview the file again to get a new token.');
        }

        return [
            'sha256' => $payload['sha256'],
            'preview_id' => $payload['preview_id'],
            'exp' => $payload['exp'],
            'jti' => $payload['jti'],
        ];
    }

    /**
     * Reserves a nonce as spent. Returns false when it was already used.
     */
    public function reserve(string $jti, int $expiresAt): bool
    {
        if (!is_dir($this->stateDirectory)
            && !@mkdir($this->stateDirectory, 0775, true)
            && !is_dir($this->stateDirectory)
        ) {
            throw new RuntimeException('Unable to create the MCP state directory.');
        }

        $path = $this->stateDirectory . '/used-tokens.jsonl';
        $handle = @fopen($path, 'c+');

        if ($handle === false) {
            throw new RuntimeException('Unable to open the token registry.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the token registry.');
            }

            rewind($handle);

            while (($line = fgets($handle)) !== false) {
                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                $record = json_decode($line, true);

                if (is_array($record) && ($record['jti'] ?? null) === $jti) {
                    return false;
                }
            }

            fseek($handle, 0, SEEK_END);
            fwrite($handle, json_encode(
                ['jti' => $jti, 'exp' => $expiresAt],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ) . "\n");
            fflush($handle);

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
