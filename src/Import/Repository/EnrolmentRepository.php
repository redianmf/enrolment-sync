<?php

declare(strict_types=1);

namespace App\Import\Repository;

use App\Import\Row\EnrolmentRow;
use App\Import\Row\StoredEnrolment;

/**
 * The core's view of storage. Keeping this interface free of PDO types is what
 * lets the import rules be tested without a driver, and what lets the apply
 * transaction wrap the same repository in a later ticket.
 */
interface EnrolmentRepository
{
    /**
     * @param list<array{email: string, course_code: string}> $keys
     * @return array<string, StoredEnrolment> keyed by StoredEnrolment::key()
     */
    public function findByKeys(array $keys): array;

    public function create(EnrolmentRow $row): bool;

    public function update(EnrolmentRow $row): bool;
}
