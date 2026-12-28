<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * De qué versión parte el borrador de un documento (document_draft.source_id), para decirlo al corregir una versión devuelta (MySQL/MariaDB).
 */
final class Version20261228170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'De qué versión parte el borrador de un documento (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE document_draft ADD source_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE document_draft ADD CONSTRAINT FK_2FDDE0E6953C1C61 FOREIGN KEY (source_id) REFERENCES document_revision (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6953C1C61 ON document_draft (source_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE document_draft DROP FOREIGN KEY FK_2FDDE0E6953C1C61');
        $this->addSql('DROP INDEX IDX_2FDDE0E6953C1C61 ON document_draft');
        $this->addSql('ALTER TABLE document_draft DROP source_id');
    }
}
