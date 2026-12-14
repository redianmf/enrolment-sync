<?php

declare(strict_types=1);

namespace App\Database;

use App\Import\Transaction\ImportTransaction;
use PDO;
use Throwable;

/**
 * One transaction and one global lock for every apply.
 *
 * The advisory lock is transaction-scoped, so a second apply waits here rather
 * than classifying against state the first apply is still changing. A dry run
 * never enters this class.
 */
final class PdoImportTransaction implements ImportTransaction
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function run(callable $operation): mixed
    {
        $this->pdo->beginTransaction();

        try {
            $this->pdo->query("SELECT pg_advisory_xact_lock(hashtext('enrolment-sync:apply'))");
            $result = $operation();
            $this->pdo->commit();

            return $result;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }
}
