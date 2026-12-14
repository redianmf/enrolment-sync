<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

final class SchemaInstaller
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $schemaPath,
    ) {
    }

    public function install(): void
    {
        $sql = file_get_contents($this->schemaPath);

        if ($sql === false) {
            throw new RuntimeException(sprintf('Unable to read the schema file: %s', $this->schemaPath));
        }

        $this->pdo->exec($sql);
    }
}
