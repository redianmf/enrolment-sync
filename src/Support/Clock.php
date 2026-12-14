<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

/**
 * Time as a dependency, so expiry can be tested without sleeping.
 */
interface Clock
{
    public function now(): DateTimeImmutable;
}
