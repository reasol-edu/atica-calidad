<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * «Revisado por»: la persona que revisa una versión redactada en la aplicación antes de que siga adelante, y cuándo lo confirmó (SQLite).
 *
 * Al bajarla, lo que esperaba a esa persona queda pendiente de quien aprueba en la carpeta.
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

        $this->addSql('CREATE TABLE document_revision_check (id BLOB NOT NULL, confirmed_at DATETIME DEFAULT NULL, revision_id BLOB NOT NULL, teacher_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_6B4D73201DFA7C8F FOREIGN KEY (revision_id) REFERENCES document_revision (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_6B4D732041807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uq_document_revision_check_revision ON document_revision_check (revision_id)');
        $this->addSql('CREATE INDEX IDX_6B4D732041807E1D ON document_revision_check (teacher_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('DROP TABLE document_revision_check');
    }
}
