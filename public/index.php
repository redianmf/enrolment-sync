<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Database\Connection;
use App\Support\Config;

header('Content-Type: application/json');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path !== '/health') {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);

    return;
}

try {
    Connection::fromConfig(Config::fromEnvironment())->query('SELECT 1');
    http_response_code(200);
    echo json_encode(['status' => 'ok']);
} catch (Throwable) {
    http_response_code(503);
    echo json_encode(['status' => 'unavailable']);
}
