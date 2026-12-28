<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * «Revisado por»: el perfil (o el elemento de su lista) que revisa una versión redactada en la aplicación antes de que siga adelante, quién contestó
 * y cuándo lo confirmó (SQLite).
 *
 * Al bajarla, lo que esperaba a ese perfil queda pendiente de quien aprueba en la carpeta.
 */
final class Version20261228150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Quién revisa una versión redactada en la aplicación antes de aprobarla, y cuándo (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('CREATE TABLE document_revision_check (id BLOB NOT NULL, limited BOOLEAN NOT NULL, confirmed_at DATETIME DEFAULT NULL, revision_id BLOB NOT NULL, profile_id BLOB DEFAULT NULL, list_item_id BLOB DEFAULT NULL, checked_by_id BLOB DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_6B4D73201DFA7C8F FOREIGN KEY (revision_id) REFERENCES document_revision (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6B4D7320CCFA12B8 FOREIGN KEY (profile_id) REFERENCES specific_profile (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6B4D7320CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6B4D73202199DB86 FOREIGN KEY (checked_by_id) REFERENCES teacher (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uq_document_revision_check_revision ON document_revision_check (revision_id)');
        $this->addSql('CREATE INDEX IDX_6B4D7320CCFA12B8 ON document_revision_check (profile_id)');
        $this->addSql('CREATE INDEX IDX_6B4D7320CE208F53 ON document_revision_check (list_item_id)');
        $this->addSql('CREATE INDEX IDX_6B4D73202199DB86 ON document_revision_check (checked_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('DROP TABLE document_revision_check');
    }
}
