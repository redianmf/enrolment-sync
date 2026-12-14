<?php

declare(strict_types=1);

namespace App\Support;

final readonly class Config
{
    public function __construct(
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
        public string $appTimezone,
        public string $previewCacheDir = 'storage/previews',
        public string $uploadDir = 'storage/uploads',
        public string $mcpStateDir = 'storage/mcp',
        public string $appKey = '',
        public int $previewTtlSeconds = 1800,
        public int $maxUploadBytes = 64_000_000,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $ttlSeconds = getenv('PREVIEW_TTL_SECONDS');

        return new self(
            dbHost: self::env('DB_HOST', 'db'),
            dbPort: (int) self::env('DB_PORT', '5432'),
            dbName: self::env('DB_NAME', 'sync'),
            dbUser: self::env('DB_USER', 'sync'),
            dbPassword: self::env('DB_PASSWORD', 'sync'),
            appTimezone: self::env('APP_TIMEZONE', 'Pacific/Auckland'),
            previewCacheDir: self::env('PREVIEW_CACHE_DIR', 'storage/previews'),
            uploadDir: self::env('UPLOAD_DIR', 'storage/uploads'),
            mcpStateDir: self::env('MCP_STATE_DIR', 'storage/mcp'),
            appKey: getenv('APP_KEY') ?: '',
            previewTtlSeconds: $ttlSeconds === false || $ttlSeconds === ''
                ? max(0, (int) self::env('PREVIEW_TTL_MINUTES', '30')) * 60
                : max(0, (int) $ttlSeconds),
            maxUploadBytes: max(0, (int) self::env('MAX_UPLOAD_BYTES', '64000000')),
        );
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        return $value === false || $value === '' ? $default : $value;
    }
}
