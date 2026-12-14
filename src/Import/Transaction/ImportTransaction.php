<?php

declare(strict_types=1);

namespace App\Import\Transaction;

/**
 * The core asks for atomicity without knowing how it is provided. The PDO
 * implementation adds the apply lock; the core stays free of database types.
 */
interface ImportTransaction
{
    /**
     * Runs the operation in one transaction, committing on success and rolling
     * back on any throwable.
     */
    public function run(callable $operation): mixed;
}
