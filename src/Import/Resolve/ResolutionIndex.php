<?php

declare(strict_types=1);

namespace App\Import\Resolve;

use App\Import\Classify\Reason;
use App\Import\Row\Validator;

/**
 * The compact result of looking at the whole file before looking at storage.
 *
 * Only three things are kept per surviving row: which roles appear for a
 * person and course, when a person-course-role was first seen, and why any
 * later repeat lost. Holding neither rows nor raw lines is what keeps a
 * 200,000-row file inside the memory limit.
 */
final class ResolutionIndex
{
    /**
     * @param array<string, int> $roleMasks  person-course key => bitmask of roles seen
     * @param array<string, string> $firstSeen  person-course-role key => "line:timestamp"
     * @param array<int, array{reason: Reason, firstLine: int}> $repeats  line => outcome
     */
    public function __construct(
        private readonly array $roleMasks,
        private readonly array $firstSeen,
        private readonly array $repeats,
    ) {
    }

    public static function key(string $email, string $courseCode): string
    {
        return $email . "\0" . $courseCode;
    }

    public function hasRoleConflict(string $email, string $courseCode): bool
    {
        $mask = $this->roleMasks[self::key($email, $courseCode)] ?? 0;

        return ($mask & ($mask - 1)) !== 0;
    }

    /**
     * @return list<string>
     */
    public function rolesFor(string $email, string $courseCode): array
    {
        $mask = $this->roleMasks[self::key($email, $courseCode)] ?? 0;
        $roles = [];

        foreach (Validator::ROLES as $index => $role) {
            if (($mask & (1 << $index)) !== 0) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /**
     * @return array{reason: Reason, firstLine: int}|null
     */
    public function repeat(int $line): ?array
    {
        return $this->repeats[$line] ?? null;
    }
}
