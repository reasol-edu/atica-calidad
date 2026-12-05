<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** «No heredar»: un elemento del catálogo puede dejar de heredar las asociaciones de los de arriba; todos heredan, como hasta ahora (MySQL). */
final class Version20261206100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Columna list_item.inherits_associations («No heredar»), verdadera para todos (MySQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL.');

        $this->addSql('ALTER TABLE list_item ADD inherits_associations TINYINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL.');

        $this->addSql('ALTER TABLE list_item DROP inherits_associations');
    }
}
