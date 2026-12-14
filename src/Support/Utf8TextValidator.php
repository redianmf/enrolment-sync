<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Streaming UTF-8 validation shared by the HTTP upload surface and MCP.
 *
 * Validation runs in C-speed chunks, carrying a multibyte sequence split
 * across a chunk boundary into the next chunk. A NUL byte is also rejected:
 * it is valid UTF-8 but not valid PostgreSQL text.
 */
final class Utf8TextValidator
{
    public static function isValidFile(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $carry = '';

            while (!feof($handle)) {
                $chunk = fread($handle, 65536);

                if ($chunk === false) {
                    return false;
                }

                $data = $carry . $chunk;
                $tail = self::incompleteTailLength($data);
                $validPart = $tail === 0 ? $data : substr($data, 0, -$tail);
                $carry = $tail === 0 ? '' : substr($data, -$tail);

                if (!self::isValidText($validPart)) {
                    return false;
                }
            }

            return $carry === '' || self::isValidText($carry);
        } finally {
            fclose($handle);
        }
    }

    private static function isValidText(string $text): bool
    {
        return !str_contains($text, "\0") && mb_check_encoding($text, 'UTF-8');
    }

    /**
     * Length of a possibly incomplete multibyte sequence at the end of $data
     * (0 when the last sequence is complete), so it can be carried over.
     */
    private static function incompleteTailLength(string $data): int
    {
        $length = strlen($data);

        for ($index = $length - 1; $index >= max(0, $length - 4); $index--) {
            $byte = ord($data[$index]);

            if ($byte >= 0x80 && $byte <= 0xBF) {
                continue;
            }

            if ($byte < 0x80) {
                return 0;
            }

            $expected = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : 2);
            $present = $length - $index;

            return $present < $expected ? $present : 0;
        }

        return 0;
    }
}
