<?php

declare(strict_types=1);

namespace App\Import\Row;

/**
 * What the database currently holds for one person and course.
 *
 * Timestamps are epoch seconds so comparison with a file row is integer
 * arithmetic, never a timezone-sensitive string comparison.
 */
final readonly class StoredEnrolment
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public string $status,
        public int $startsAt,
        public int $endsAt,
        public int $sourceUpdatedAt,
    ) {
    }

    public static function key(string $email, string $courseCode): string
    {
        return $email . "\0" . $courseCode;
    }

    public function matches(EnrolmentRow $row): bool
    {
        return $this->firstName === $row->firstName
            && $this->lastName === $row->lastName
            && $this->role === $row->role
            && $this->status === $row->status
            && $this->startsAt === $row->startsAt->getTimestamp()
            && $this->endsAt === $row->endsAt->getTimestamp()
            && $this->sourceUpdatedAt === $row->sourceUpdatedAt->getTimestamp();
    }
}
