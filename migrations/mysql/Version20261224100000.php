<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un indicador calculado desde documentos puede contar las entregas por el día en que se aprobaron (modo «fecha de aprobación») en vez de
 * por el ciclo de la actividad: la columna nueva vale «cycle» para todos los existentes, que siguen como estaban (MySQL).
 */
final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Modo de periodo (ciclo o fecha de aprobación) de los indicadores calculados desde documentos (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql("ALTER TABLE indicator_form_source ADD period_mode VARCHAR(12) DEFAULT 'cycle' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE indicator_form_source DROP COLUMN period_mode');
    }
}
