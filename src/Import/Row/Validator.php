<?php

declare(strict_types=1);

namespace App\Import\Row;

use App\Import\Classify\Reason;

/**
 * Applies the brief's validation rules in a fixed order so that each row
 * reports exactly one reason, and so that a row which fails validation takes
 * no part in any later check.
 */
final class Validator
{
    public const ROLES = ['student', 'teacher', 'assistant'];

    public const STATUSES = ['active', 'suspended'];

    private const REQUIRED_FIELDS = [
        'email',
        'course_code',
        'role',
        'status',
        'starts_at',
        'ends_at',
        'source_updated_at',
    ];

    public function __construct(private readonly Normalizer $normalizer)
    {
    }

    /**
     * The person-course identity a row names, even when the row is invalid.
     *
     * Reconciliation uses this to protect stored data: a row that cannot be
     * applied must still not authorise deleting the enrolment it mentions.
     *
     * @param array<string, string> $raw
     */
    public function personCourseKey(array $raw): ?string
    {
        $email = $this->normalizer->email($raw['email'] ?? '');
        $courseCode = trim($raw['course_code'] ?? '');

        if ($email === '' || $courseCode === '') {
            return null;
        }

        return StoredEnrolment::key($email, $courseCode);
    }

    /**
     * @param array<string, string> $raw
     */
    public function validate(array $raw): ValidationOutcome
    {
        $email = $this->normalizer->email($raw['email']);
        $firstName = $this->normalizer->name($raw['first_name']);
        $lastName = $this->normalizer->name($raw['last_name']);
        $courseCode = trim($raw['course_code']);
        $role = $this->normalizer->enum($raw['role']);
        $status = $this->normalizer->enum($raw['status']);

        $values = [
            'email' => $email,
            'course_code' => $courseCode,
            'role' => $role,
            'status' => $status,
            'starts_at' => trim($raw['starts_at']),
            'ends_at' => trim($raw['ends_at']),
            'source_updated_at' => trim($raw['source_updated_at']),
        ];

        $missing = array_keys(array_filter(
            $values,
            static fn (string $value): bool => $value === '',
        ));

        if ($firstName === '' && $lastName === '') {
            $missing[] = 'first_name and last_name';
        }

        if ($missing !== []) {
            return ValidationOutcome::rejected(
                Reason::MissingField,
                sprintf('missing required field(s): %s', implode(', ', $missing)),
            );
        }

        if (!in_array($role, self::ROLES, true)) {
            return ValidationOutcome::rejected(
                Reason::MissingField,
                sprintf('role "%s" is not one of %s', $role, implode('|', self::ROLES)),
            );
        }

        if (!in_array($status, self::STATUSES, true)) {
            return ValidationOutcome::rejected(
                Reason::MissingField,
                sprintf('status "%s" is not one of %s', $status, implode('|', self::STATUSES)),
            );
        }

        if (!$this->isValidEmail($email)) {
            return ValidationOutcome::rejected(
                Reason::InvalidEmail,
                sprintf('"%s" is not a valid email address', $raw['email']),
            );
        }

        $startsAt = $this->normalizer->timestamp($values['starts_at']);
        $endsAt = $this->normalizer->timestamp($values['ends_at']);
        $sourceUpdatedAt = $this->normalizer->timestamp($values['source_updated_at']);

        foreach ([
            'starts_at' => [$values['starts_at'], $startsAt],
            'ends_at' => [$values['ends_at'], $endsAt],
            'source_updated_at' => [$values['source_updated_at'], $sourceUpdatedAt],
        ] as $field => [$value, $parsed]) {
            if ($parsed === null) {
                return ValidationOutcome::rejected(
                    Reason::BadDate,
                    sprintf('%s "%s" is not a valid ISO-8601 timestamp', $field, $value),
                );
            }
        }

        if ($endsAt < $startsAt) {
            return ValidationOutcome::rejected(
                Reason::EndsBeforeStart,
                sprintf('ends_at %s is before starts_at %s', $values['ends_at'], $values['starts_at']),
            );
        }

        return ValidationOutcome::accepted(
            new EnrolmentRow(
                email: $email,
                firstName: $firstName,
                lastName: $lastName,
                courseCode: $courseCode,
                role: $role,
                status: $status,
                startsAt: $startsAt,
                endsAt: $endsAt,
                sourceUpdatedAt: $sourceUpdatedAt,
            ),
            $this->incompleteNameWarning($firstName, $lastName),
        );
    }

    private function isValidEmail(string $email): bool
    {
        if ($email === '' || strlen($email) > 254 || str_contains($email, ' ')) {
            return false;
        }

        $parts = explode('@', $email);

        if (count($parts) !== 2) {
            return false;
        }

        [$local, $domain] = $parts;

        if ($local === '' || $domain === '' || !str_contains($domain, '.')) {
            return false;
        }

        return !str_starts_with($domain, '.')
            && !str_ends_with($domain, '.')
            && !str_contains($domain, '..');
    }

    private function incompleteNameWarning(string $firstName, string $lastName): ?string
    {
        if ($firstName === '') {
            return 'first_name is empty; the enrolment was accepted';
        }

        if ($lastName === '') {
            return 'last_name is empty; the enrolment was accepted';
        }

        return null;
    }
}
