<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Database\SchemaInstaller;

final class CreateSchemaTest extends IntegrationTestCase
{
    public function testSchemaCreationCanRunTwiceWithoutFailing(): void
    {
        $installer = new SchemaInstaller($this->pdo, $this->root . '/db/schema.sql');

        $installer->install();
        $installer->install();

        $table = $this->pdo->query("SELECT to_regclass('public.enrolments')")->fetchColumn();

        self::assertNotNull($table, 'The enrolments table should exist after create-schema.');
    }

    public function testCreateSchemaCommandIsIdempotent(): void
    {
        $first = $this->runCli(['create-schema']);
        $second = $this->runCli(['create-schema']);

        self::assertSame(0, $first['exit'], $first['stderr']);
        self::assertSame(0, $second['exit'], $second['stderr']);
    }
}
