<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Database\Connection;
use App\Database\PdoImportTransaction;
use App\Import\Csv\Reader;
use App\Import\Importer;
use App\Import\Resolve\InFileResolver;
use App\Import\Row\Normalizer;
use App\Import\Row\Validator;
use App\Preview\PreviewBuilder;
use App\Preview\PreviewStore;
use App\Repository\PdoEnrolmentRepository;
use App\Support\Clock;
use App\Support\Config;
use App\Support\SystemClock;
use DateTimeZone;
use PDO;

/**
 * Wires the MCP server around the same import core and preview store the
 * HTTP surface uses.
 */
final class ServerFactory
{
    public static function create(Config $config, string $root, ?Clock $clock = null): McpServer
    {
        $pdo = Connection::fromConfig($config);
        $clock ??= new SystemClock();
        $store = new PreviewStore(
            self::path($root, $config->previewCacheDir),
            self::path($root, $config->uploadDir),
            $clock,
            $config->previewTtlSeconds,
        );
        $importer = self::importer($config, $pdo);
        $builder = new PreviewBuilder($importer, new Reader(), $store, $clock);
        $tokens = new TokenService(
            $config->appKey,
            self::path($root, $config->mcpStateDir),
            $clock,
            $config->previewTtlSeconds,
        );

        return new McpServer(new ImportTools(
            $importer,
            $builder,
            $store,
            $tokens,
            $config->maxUploadBytes,
        ));
    }

    private static function importer(Config $config, PDO $pdo): Importer
    {
        $validator = new Validator(new Normalizer(new DateTimeZone($config->appTimezone)));

        return new Importer(
            new Reader(),
            $validator,
            new InFileResolver($validator),
            new PdoEnrolmentRepository($pdo),
            new PdoImportTransaction($pdo),
        );
    }

    private static function path(string $root, string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1) {
            return $path;
        }

        return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $path;
    }
}
