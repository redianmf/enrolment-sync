<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Http\AppFactory;
use App\Support\Config;
use PDOException;
use Throwable;

$fail = static function (int $status, string $code, string $title, string $detail): void {
    error_log(sprintf('HTTP bootstrap failure [%s]: %s', $code, $detail));

    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/problem+json; charset=utf-8');
    }

    echo json_encode([
        'type' => 'about:blank',
        'title' => $title,
        'status' => $status,
        'code' => $code,
        'detail' => $detail,
    ], JSON_UNESCAPED_SLASHES);
};

try {
    $app = AppFactory::create(Config::fromEnvironment(), dirname(__DIR__));
    $app->run();
} catch (PDOException) {
    $fail(503, 'database_unavailable', 'Database unavailable', 'The database could not be reached.');
} catch (Throwable $exception) {
    $fail(500, 'server_error', 'Server error', 'The request could not be completed.');
}
