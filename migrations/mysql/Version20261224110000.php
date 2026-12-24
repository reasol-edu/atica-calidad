<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un comentario de revisión sobre una tabla puede señalar una fila o una celda (fila y columna): dos columnas nuevas, nulas en los
 * comentarios que ya había, que siguen refiriéndose al bloque entero (MySQL/MariaDB).
 */
final class Version20261224110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fila y columna opcionales en los comentarios de revisión de documentos (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE form_comment ADD row_key VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE form_comment ADD column_key VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE form_comment DROP COLUMN row_key');
        $this->addSql('ALTER TABLE form_comment DROP COLUMN column_key');
    }
}
