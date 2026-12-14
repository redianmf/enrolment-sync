<?php

declare(strict_types=1);

namespace App\Import\Classify;

/**
 * The five actions are part of the CLI and HTTP contracts, so values must never
 * change. A row that is rejected by validation is still a `skip`: rejections are
 * data, not failures.
 */
enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';
}
