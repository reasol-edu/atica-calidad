<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * De qué versión parte el borrador de un documento (document_draft.source_id), para decirlo al corregir una versión devuelta (PostgreSQL).
 */
final class Version20261228170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'De qué versión parte el borrador de un documento (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('ALTER TABLE document_draft ADD source_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE document_draft ADD CONSTRAINT FK_2FDDE0E6953C1C61 FOREIGN KEY (source_id) REFERENCES document_revision (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6953C1C61 ON document_draft (source_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('ALTER TABLE document_draft DROP CONSTRAINT FK_2FDDE0E6953C1C61');
        $this->addSql('DROP INDEX IDX_2FDDE0E6953C1C61');
        $this->addSql('ALTER TABLE document_draft DROP source_id');
    }
}
