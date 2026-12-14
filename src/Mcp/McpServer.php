<?php

declare(strict_types=1);

namespace App\Mcp;

use DomainException;
use JsonException;
use PDOException;
use Throwable;

/**
 * Minimal Model Context Protocol server over stdio (newline-delimited
 * JSON-RPC 2.0).
 *
 * Stdout carries protocol messages only; diagnostics go to stderr. A failed
 * tool call is reported as a tool result with `isError: true` and never
 * terminates the loop — the next request is handled normally. The stream is
 * injected so tests can drive the exact transport in-process.
 */
final class McpServer
{
    private const DEFAULT_PROTOCOL_VERSION = '2024-11-05';

    public function __construct(private readonly ImportTools $tools)
    {
    }

    /**
     * @param resource $input
     * @param resource $output
     */
    public function run(mixed $input, mixed $output): void
    {
        while (($line = fgets($input)) !== false) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $this->handle($line, $output);
        }
    }

    /**
     * @param resource $output
     */
    private function handle(string $line, mixed $output): void
    {
        try {
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->write($output, null, error: ['code' => -32700, 'message' => 'Parse error: invalid JSON.']);

            return;
        }

        if (!is_array($request) || !is_string($request['method'] ?? null)) {
            $this->write($output, null, error: ['code' => -32600, 'message' => 'Invalid request: missing method.']);

            return;
        }

        $hasId = array_key_exists('id', $request);
        $id = $request['id'] ?? null;
        $method = $request['method'];
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        if (!$hasId && str_starts_with($method, 'notifications/')) {
            return;
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => [],
                'tools/list' => ['tools' => self::toolDefinitions()],
                'tools/call' => $this->callTool($params),
                default => null,
            };
        } catch (Throwable $exception) {
            $this->write($output, $id, error: ['code' => -32603, 'message' => 'Internal error.']);
            error_log(sprintf('MCP request failed: %s', $exception->getMessage()));

            return;
        }

        if ($result === null) {
            $this->write($output, $id, error: [
                'code' => -32601,
                'message' => sprintf('Method not found: %s', $method),
            ]);

            return;
        }

        if ($hasId) {
            $this->write($output, $id, result: $result);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $version = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => is_string($version) && $version !== '' ? $version : self::DEFAULT_PROTOCOL_VERSION,
            'capabilities' => ['tools' => []],
            'serverInfo' => ['name' => 'enrolment-sync', 'version' => '0.1.0'],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if (!is_string($name) || $name === '') {
            return self::toolError('Missing tool name.');
        }

        try {
            $payload = match ($name) {
                'preview_import' => $this->tools->preview(self::stringArgument($arguments, 'path')),
                'apply_import' => $this->tools->apply(
                    self::stringArgument($arguments, 'path'),
                    self::stringArgument($arguments, 'token'),
                ),
                default => null,
            };
        } catch (DomainException $exception) {
            return self::toolError($exception->getMessage());
        } catch (PDOException $exception) {
            error_log(sprintf('MCP database error: %s', $exception->getMessage()));

            return self::toolError('The database could not be reached.');
        }

        if ($payload === null) {
            return self::toolError(sprintf(
                'Unknown tool: %s. Available tools: preview_import, apply_import.',
                $name,
            ));
        }

        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]],
            'isError' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function toolError(string $message): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $message]],
            'isError' => true,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function stringArgument(array $arguments, string $key): string
    {
        $value = $arguments[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function toolDefinitions(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Preview a SIS enrolment CSV without writing anything: returns the per-action summary and a single-use token bound to this exact file, for use with apply_import.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => 'Path to the CSV file to preview.',
                        ],
                    ],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply a previously previewed CSV. Requires the single-use token returned by preview_import for the same file; refuses without a valid, unexpired, unused token.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => 'Path to the same CSV file that was previewed.',
                        ],
                        'token' => [
                            'type' => 'string',
                            'description' => 'Single-use token returned by preview_import for this file.',
                        ],
                    ],
                    'required' => ['path', 'token'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param resource $output
     * @param array<string, mixed>|null $result
     * @param array{code: int, message: string}|null $error
     */
    private function write(mixed $output, mixed $id, ?array $result = null, ?array $error = null): void
    {
        $message = ['jsonrpc' => '2.0', 'id' => $id];

        if ($error !== null) {
            $message['error'] = $error;
        } else {
            $message['result'] = $result ?? [];
        }

        fwrite($output, json_encode(
            $message,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");
        fflush($output);
    }
}
