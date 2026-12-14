<?php

declare(strict_types=1);

namespace App\Import\Row;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Turns raw CSV values into the one representation the database should hold.
 *
 * This class does not judge whether a value is acceptable — that is the
 * validator's job — but it refuses to guess at ambiguous input, returning
 * null when a timestamp cannot be resolved to exactly one instant.
 */
final class Normalizer
{
    private const ISO_8601 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/';

    public function __construct(private readonly DateTimeZone $timezone)
    {
    }

    public function email(string $value): string
    {
        return strtolower(trim($value));
    }

    public function name(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    public function enum(string $value): string
    {
        return strtolower(trim($value));
    }

    /**
     * Parses an ISO-8601 timestamp and returns it in UTC.
     *
     * Values without an offset are read in the institution's timezone. Where a
     * local time occurs twice (clocks going back) the earlier instant wins;
     * where it does not exist at all (clocks going forward) the result is null
     * rather than an invented time.
     */
    public function timestamp(string $value): ?DateTimeImmutable
    {
        $value = trim($value);

        if ($value === '' || preg_match(self::ISO_8601, $value) !== 1) {
            return null;
        }

        try {
            $parsed = new DateTimeImmutable($value, $this->timezone);
        } catch (Exception) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();

        if (is_array($errors) && ($errors['error_count'] > 0 || $errors['warning_count'] > 0)) {
            return null;
        }

        if ($this->hasExplicitOffset($value)) {
            return $parsed->setTimezone(new DateTimeZone('UTC'));
        }

        $candidates = $this->localTimeCandidates($value);

        if ($candidates === []) {
            return null;
        }

        return $candidates[0]->setTimezone(new DateTimeZone('UTC'));
    }

    private function hasExplicitOffset(string $value): bool
    {
        return preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', $value) === 1;
    }

    /**
     * @return list<DateTimeImmutable> every real instant matching the wall time, earliest first
     */
    private function localTimeCandidates(string $value): array
    {
        $wallTime = substr($value, 0, 19);
        $probe = new DateTimeImmutable($value, $this->timezone);
        $offsets = [];

        foreach ([-1, 0, 1] as $days) {
            $offsets[$probe->modify(sprintf('%+d day', $days))->getOffset()] = true;
        }

        $candidates = [];

        foreach (array_keys($offsets) as $offset) {
            $zone = new DateTimeZone(sprintf(
                '%s%02d:%02d',
                $offset < 0 ? '-' : '+',
                intdiv(abs($offset), 3600),
                intdiv(abs($offset) % 3600, 60),
            ));

            $candidate = new DateTimeImmutable($value, $zone);

            if ($candidate->setTimezone($this->timezone)->format('Y-m-d\TH:i:s') !== $wallTime) {
                continue;
            }

            $candidates[$candidate->getTimestamp()] = $candidate;
        }

        ksort($candidates);

        return array_values($candidates);
    }
}
