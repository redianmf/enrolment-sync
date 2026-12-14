<?php

declare(strict_types=1);

namespace App\Import\Row;

use App\Import\ImportException;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Normalises the parts of a row that have one unambiguous representation:
 * a lowercased email, whitespace-collapsed names, a lowercased enumeration,
 * and a UTC timestamp derived from the institution's local time.
 *
 * Validation of *whether* a value is acceptable belongs to the validator.
 */
final class Normalizer
{
    public function __construct(private readonly DateTimeZone $timezone)
    {
    }

    /**
     * @param array<string, string> $row
     * @return array<string, string>
     */
    public function normalise(array $row): array
    {
        return [
            'email' => strtolower(trim($row['email'])),
            'first_name' => $this->name($row['first_name']),
            'last_name' => $this->name($row['last_name']),
            'course_code' => trim($row['course_code']),
            'role' => strtolower(trim($row['role'])),
            'status' => strtolower(trim($row['status'])),
            'starts_at' => $this->timestamp($row['starts_at'], 'starts_at'),
            'ends_at' => $this->timestamp($row['ends_at'], 'ends_at'),
            'source_updated_at' => $this->timestamp($row['source_updated_at'], 'source_updated_at'),
        ];
    }

    private function name(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private function timestamp(string $value, string $field): string
    {
        $value = trim($value);

        if ($value === '') {
            throw new ImportException(sprintf('The field %s is empty.', $field));
        }

        try {
            $moment = new DateTimeImmutable($value, $this->timezone);
        } catch (Exception) {
            throw new ImportException(sprintf(
                'The value "%s" in %s is not a valid timestamp.',
                $value,
                $field,
            ));
        }

        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
