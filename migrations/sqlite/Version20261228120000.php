<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Documentos redactados en la aplicación: el borrador de un documento (document_draft), el texto congelado de cada revisión
 * (written_revision), las imágenes del texto (written_image) y los guiones de cada centro (document_outline) (SQLite).
 *
 * Bajar la migración pierde los borradores, los guiones y el texto de lo redactado; los PDF publicados se conservan.
 */
final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Documentos redactados en la aplicación y guiones: borradores, texto de cada revisión, imágenes y guiones del centro (SQLite). Al bajarla se pierden, salvo los PDF publicados';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('CREATE TABLE document_draft (id BLOB NOT NULL, content CLOB NOT NULL, code VARCHAR(40) DEFAULT NULL, version INTEGER NOT NULL, updated_at DATETIME NOT NULL, document_id BLOB NOT NULL, created_by_id BLOB DEFAULT NULL, updated_by_id BLOB DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_2FDDE0E6C33F7837 FOREIGN KEY (document_id) REFERENCES document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2FDDE0E6B03A8386 FOREIGN KEY (created_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_2FDDE0E6896DBBDE FOREIGN KEY (updated_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE TABLE written_image (id BLOB NOT NULL, mime_type VARCHAR(100) NOT NULL, uploaded_at DATETIME NOT NULL, document_id BLOB NOT NULL, file_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_C4B3ECB4C33F7837 FOREIGN KEY (document_id) REFERENCES document (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_C4B3ECB493CB796C FOREIGN KEY (file_id) REFERENCES document_file (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE TABLE document_outline (id BLOB NOT NULL, name VARCHAR(255) NOT NULL, description VARCHAR(255) DEFAULT NULL, content CLOB NOT NULL, active BOOLEAN NOT NULL, position INTEGER NOT NULL, updated_at DATETIME NOT NULL, educational_centre_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_E310F43961F9EE23 FOREIGN KEY (educational_centre_id) REFERENCES educational_centre (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE TABLE written_revision (id BLOB NOT NULL, content CLOB NOT NULL, code VARCHAR(40) DEFAULT NULL, revision_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_5473FD4F1DFA7C8F FOREIGN KEY (revision_id) REFERENCES document_revision (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uq_document_draft_document ON document_draft (document_id)');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6B03A8386 ON document_draft (created_by_id)');
        $this->addSql('CREATE INDEX IDX_2FDDE0E6896DBBDE ON document_draft (updated_by_id)');
        $this->addSql('CREATE INDEX idx_written_image_document ON written_image (document_id)');
        $this->addSql('CREATE INDEX IDX_C4B3ECB493CB796C ON written_image (file_id)');
        $this->addSql('CREATE INDEX idx_document_outline_centre ON document_outline (educational_centre_id)');
        $this->addSql('CREATE UNIQUE INDEX uq_written_revision_revision ON written_revision (revision_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('DROP TABLE written_revision');
        $this->addSql('DROP TABLE written_image');
        $this->addSql('DROP TABLE document_draft');
        $this->addSql('DROP TABLE document_outline');
    }
}
