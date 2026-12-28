<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * De qué versión parte el borrador de un documento (document_draft.source_id), para decirlo al corregir una versión devuelta (SQLite).
 */
final class Version20261228170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'De qué versión parte el borrador de un documento (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('CREATE TEMPORARY TABLE __temp__document_draft AS SELECT id, content, code, version, updated_at, document_id, created_by_id, updated_by_id FROM document_draft');
        $this->addSql('DROP TABLE document_draft');
        $this->addSql('CREATE TABLE document_draft (id BLOB NOT NULL, content CLOB NOT NULL, code VARCHAR(40) DEFAULT NULL, version INTEGER NOT NULL, updated_at DATETIME NOT NULL, document_id BLOB NOT NULL, created_by_id BLOB DEFAULT NULL, updated_by_id BLOB DEFAULT NULL, source_id BLOB DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_2FDDE0E6C33F7837 FOREIGN KEY (document_id) REFERENCES document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2FDDE0E6B03A8386 FOREIGN KEY (created_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2FDDE0E6896DBBDE FOREIGN KEY (updated_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2FDDE0E6953C1C61 FOREIGN KEY (source_id) REFERENCES document_revision (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO document_draft (id, content, code, version, updated_at, document_id, created_by_id, updated_by_id) SELECT id, content, code, version, updated_at, document_id, created_by_id, updated_by_id FROM __temp__document_draft');
        $this->addSql('DROP TABLE __temp__document_draft');
        $this->addSql('CREATE UNIQUE INDEX uq_document_draft_document ON document_draft (document_id)');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6B03A8386 ON document_draft (created_by_id)');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6896DBBDE ON document_draft (updated_by_id)');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6953C1C61 ON document_draft (source_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('CREATE TEMPORARY TABLE __temp__document_draft AS SELECT id, content, code, version, updated_at, document_id, created_by_id, updated_by_id FROM document_draft');
        $this->addSql('DROP TABLE document_draft');
        $this->addSql('CREATE TABLE document_draft (id BLOB NOT NULL, content CLOB NOT NULL, code VARCHAR(40) DEFAULT NULL, version INTEGER NOT NULL, updated_at DATETIME NOT NULL, document_id BLOB NOT NULL, created_by_id BLOB DEFAULT NULL, updated_by_id BLOB DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_2FDDE0E6C33F7837 FOREIGN KEY (document_id) REFERENCES document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2FDDE0E6B03A8386 FOREIGN KEY (created_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2FDDE0E6896DBBDE FOREIGN KEY (updated_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO document_draft (id, content, code, version, updated_at, document_id, created_by_id, updated_by_id) SELECT id, content, code, version, updated_at, document_id, created_by_id, updated_by_id FROM __temp__document_draft');
        $this->addSql('DROP TABLE __temp__document_draft');
        $this->addSql('CREATE UNIQUE INDEX uq_document_draft_document ON document_draft (document_id)');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6B03A8386 ON document_draft (created_by_id)');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6896DBBDE ON document_draft (updated_by_id)');
    }
}
