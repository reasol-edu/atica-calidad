<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Substitutions between teachers record what the substitute lost before the end: new column teacher_substitution.lost (MySQL/MariaDB).
 * Nothing existing changes.
 */
final class Version20261227100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sustituciones entre docentes: lo heredado que se perdió antes de terminar (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE teacher_substitution ADD COLUMN lost JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE teacher_substitution DROP COLUMN lost');
    }
}
