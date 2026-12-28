<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * «Revisado por»: la persona que revisa una versión redactada en la aplicación antes de que siga adelante, y cuándo lo confirmó (PostgreSQL).
 *
 * Al bajarla, lo que esperaba a esa persona queda pendiente de quien aprueba en la carpeta.
 */
final class Version20261228150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Quién revisa una versión redactada en la aplicación antes de aprobarla, y cuándo (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('CREATE TABLE document_revision_check (id UUID NOT NULL, confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, revision_id UUID NOT NULL, teacher_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_document_revision_check_revision ON document_revision_check (revision_id)');
        $this->addSql('CREATE INDEX IDX_6B4D732041807E1D ON document_revision_check (teacher_id)');
        $this->addSql('ALTER TABLE document_revision_check ADD CONSTRAINT FK_6B4D73201DFA7C8F FOREIGN KEY (revision_id) REFERENCES document_revision (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE document_revision_check ADD CONSTRAINT FK_6B4D732041807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('DROP TABLE document_revision_check');
    }
}
