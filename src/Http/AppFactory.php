<?php

declare(strict_types=1);

namespace App\Http;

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
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Factory\AppFactory as SlimAppFactory;
use Throwable;

/**
 * Builds the HTTP application around the same import core the CLI uses.
 */
final class AppFactory
{
    public static function create(Config $config, string $root, ?Clock $clock = null): App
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
        $builder = new PreviewBuilder(
            $importer,
            new Reader(),
            $store,
            $clock,
        );

        return self::build(
            $pdo,
            new PreviewController($store, $builder, $importer, $config->maxUploadBytes),
            $clock,
        );
    }

    public static function build(PDO $pdo, PreviewController $preview, Clock $clock): App
    {
        $app = SlimAppFactory::create();
        $app->addRoutingMiddleware();

        $app->get('/health', static function (
            ServerRequestInterface $request,
            ResponseInterface $response,
        ) use ($pdo): ResponseInterface {
            try {
                $pdo->query('SELECT 1');

                return Json::write($response, 200, ['status' => 'ok']);
            } catch (Throwable) {
                return Json::write($response, 503, ['status' => 'unavailable']);
            }
        });

        $app->post('/api/previews', [$preview, 'create']);
        $app->post('/api/previews/{id}/apply', [$preview, 'apply']);
        $app->get('/api/previews/{id}/rows', [$preview, 'rows']);
        $app->get('/api/previews/{id}/rejects.csv', [$preview, 'rejects']);

        $errorMiddleware = $app->addErrorMiddleware(false, true, true);
        $errorMiddleware->setDefaultErrorHandler(
            static function (
                ServerRequestInterface $request,
                Throwable $exception,
                bool $displayErrorDetails,
                bool $logErrors,
                bool $logErrorDetails,
            ) use ($app): ResponseInterface {
                return ErrorHandler::render($exception, $app->getResponseFactory()->createResponse());
            },
        );

        return $app;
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
