<?php

declare(strict_types=1);

namespace App\Http;

use JsonException;
use Psr\Http\Message\ResponseInterface;

/**
 * The only place that serialises HTTP payloads, so every error keeps the same
 * problem-style shape and no HTML can escape.
 */
final class Json
{
    /**
     * @param array<string, mixed> $payload
     */
    public static function write(ResponseInterface $response, int $status, array $payload): ResponseInterface
    {
        return self::encode($response, $status, $payload, 'application/json; charset=utf-8');
    }

    public static function problem(ResponseInterface $response, ProblemException $problem): ResponseInterface
    {
        $payload = [
            'type' => 'about:blank',
            'title' => $problem->title,
            'status' => $problem->status,
            'code' => $problem->errorCode,
            'detail' => $problem->getMessage(),
        ];

        foreach ($problem->extra as $key => $value) {
            $payload[$key] = $value;
        }

        return self::encode($response, $problem->status, $payload, 'application/problem+json; charset=utf-8');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function encode(
        ResponseInterface $response,
        int $status,
        array $payload,
        string $contentType,
    ): ResponseInterface {
        try {
            $json = json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            $json = '{"type":"about:blank","title":"Server error","status":500,'
                . '"code":"server_error","detail":"The response could not be encoded."}';
            $status = 500;
            $contentType = 'application/problem+json; charset=utf-8';
        }

        $response->getBody()->write($json);

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Cache-Control', 'no-store');
    }
}
