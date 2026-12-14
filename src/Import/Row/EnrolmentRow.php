<?php

declare(strict_types=1);

namespace App\Import\Row;

use DateTimeImmutable;

final readonly class EnrolmentRow
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public string $status,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public DateTimeImmutable $sourceUpdatedAt,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toSqlParameters(): array
    {
        return [
            'email' => $this->email,
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'course_code' => $this->courseCode,
            'role' => $this->role,
            'status' => $this->status,
            'starts_at' => $this->startsAt->format('Y-m-d H:i:s'),
            'ends_at' => $this->endsAt->format('Y-m-d H:i:s'),
            'source_updated_at' => $this->sourceUpdatedAt->format('Y-m-d H:i:s'),
        ];
    }
}
