<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** «No heredar»: un elemento del catálogo puede dejar de heredar las asociaciones de los de arriba; todos heredan, como hasta ahora (SQLite). */
final class Version20261206100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Columna list_item.inherits_associations («No heredar»), verdadera para todos (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        // ADD COLUMN with a constant default fills the existing rows: no need to rebuild the table.
        $this->addSql('ALTER TABLE list_item ADD COLUMN inherits_associations BOOLEAN DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('ALTER TABLE list_item DROP COLUMN inherits_associations');
    }
}
