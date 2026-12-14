<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\ImportException;
use PDOException;
use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Throwable;

/**
 * Maps every throwable to the one machine-readable error envelope.
 */
final class ErrorHandler
{
    public static function render(Throwable $exception, ResponseInterface $response): ResponseInterface
    {
        if ($exception instanceof ProblemException) {
            return Json::problem($response, $exception);
        }

        if ($exception instanceof HttpNotFoundException) {
            return Json::problem($response, new ProblemException(
                404,
                'not_found',
                'Not found',
                'The requested endpoint does not exist.',
            ));
        }

        if ($exception instanceof HttpMethodNotAllowedException) {
            return Json::problem($response, new ProblemException(
                405,
                'method_not_allowed',
                'Method not allowed',
                'This endpoint does not support that HTTP method.',
            ));
        }

        if ($exception instanceof ImportException) {
            return Json::problem($response, new ProblemException(
                422,
                'invalid_csv',
                'Invalid CSV',
                $exception->getMessage(),
            ));
        }

        if ($exception instanceof PDOException) {
            error_log('Database error: ' . $exception->getMessage());

            return Json::problem($response, new ProblemException(
                503,
                'database_unavailable',
                'Database unavailable',
                'The database could not be reached.',
            ));
        }

        error_log(sprintf(
            'Unhandled %s: %s in %s:%d',
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
        ));

        return Json::problem($response, new ProblemException(
            500,
            'server_error',
            'Server error',
            'The request could not be completed.',
        ));
    }
}
