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
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(
            dbHost: self::env('DB_HOST', 'db'),
            dbPort: (int) self::env('DB_PORT', '5432'),
            dbName: self::env('DB_NAME', 'sync'),
            dbUser: self::env('DB_USER', 'sync'),
            dbPassword: self::env('DB_PASSWORD', 'sync'),
            appTimezone: self::env('APP_TIMEZONE', 'Pacific/Auckland'),
        );
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        return $value === false || $value === '' ? $default : $value;
    }
}
