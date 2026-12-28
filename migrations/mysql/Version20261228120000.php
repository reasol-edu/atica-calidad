<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Documentos redactados en la aplicación: el borrador de un documento (document_draft), el texto congelado de cada revisión
 * (written_revision), las imágenes del texto (written_image) y los guiones de cada centro (document_outline) (MySQL/MariaDB).
 *
 * Bajar la migración pierde los borradores, los guiones y el texto de lo redactado; los PDF publicados se conservan.
 */
final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Documentos redactados en la aplicación y guiones: borradores, texto de cada revisión, imágenes y guiones del centro (MySQL/MariaDB). Al bajarla se pierden, salvo los PDF publicados';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('CREATE TABLE document_draft (id BINARY(16) NOT NULL, content LONGTEXT NOT NULL, code VARCHAR(40) DEFAULT NULL, version INT NOT NULL, updated_at DATETIME NOT NULL, document_id BINARY(16) NOT NULL, created_by_id BINARY(16) DEFAULT NULL, updated_by_id BINARY(16) DEFAULT NULL, UNIQUE INDEX uq_document_draft_document (document_id), INDEX IDX_2FDDE0E6B03A8386 (created_by_id), INDEX IDX_2FDDE0E6896DBBDE (updated_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE written_image (id BINARY(16) NOT NULL, mime_type VARCHAR(100) NOT NULL, uploaded_at DATETIME NOT NULL, document_id BINARY(16) NOT NULL, file_id BINARY(16) NOT NULL, INDEX idx_written_image_document (document_id), INDEX IDX_C4B3ECB493CB796C (file_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE document_outline (id BINARY(16) NOT NULL, name VARCHAR(255) NOT NULL, description VARCHAR(255) DEFAULT NULL, content LONGTEXT NOT NULL, active TINYINT NOT NULL, position INT NOT NULL, updated_at DATETIME NOT NULL, educational_centre_id BINARY(16) NOT NULL, INDEX idx_document_outline_centre (educational_centre_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE written_revision (id BINARY(16) NOT NULL, content LONGTEXT NOT NULL, code VARCHAR(40) DEFAULT NULL, revision_id BINARY(16) NOT NULL, UNIQUE INDEX uq_written_revision_revision (revision_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE document_draft ADD CONSTRAINT FK_2FDDE0E6C33F7837 FOREIGN KEY (document_id) REFERENCES document (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE document_draft ADD CONSTRAINT FK_2FDDE0E6B03A8386 FOREIGN KEY (created_by_id) REFERENCES teacher (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE document_draft ADD CONSTRAINT FK_2FDDE0E6896DBBDE FOREIGN KEY (updated_by_id) REFERENCES teacher (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE written_image ADD CONSTRAINT FK_C4B3ECB4C33F7837 FOREIGN KEY (document_id) REFERENCES document (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE written_image ADD CONSTRAINT FK_C4B3ECB493CB796C FOREIGN KEY (file_id) REFERENCES document_file (id)');
        $this->addSql('ALTER TABLE document_outline ADD CONSTRAINT FK_E310F43961F9EE23 FOREIGN KEY (educational_centre_id) REFERENCES educational_centre (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE written_revision ADD CONSTRAINT FK_5473FD4F1DFA7C8F FOREIGN KEY (revision_id) REFERENCES document_revision (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('DROP TABLE written_revision');
        $this->addSql('DROP TABLE written_image');
        $this->addSql('DROP TABLE document_draft');
        $this->addSql('DROP TABLE document_outline');
    }
}
