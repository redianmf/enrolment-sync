<?php

declare(strict_types=1);

namespace App\Import\Classify;

/**
 * The reason vocabulary is fixed by the brief. Codes are part of the CLI
 * contract, so values must never change.
 */
enum Reason: string
{
    case Ok = 'ok';
    case InvalidEmail = 'invalid_email';
    case MissingField = 'missing_field';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
    case RoleConflictInFile = 'role_conflict_in_file';
    case StaleSource = 'stale_source';
    case DuplicateInFile = 'duplicate_in_file';
}
