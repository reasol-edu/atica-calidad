<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * «Revisado por»: la persona que revisa una versión redactada en la aplicación antes de que siga adelante, y cuándo lo confirmó (MySQL/MariaDB).
 *
 * Al bajarla, lo que esperaba a esa persona queda pendiente de quien aprueba en la carpeta.
 */
final class Version20261228150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Quién revisa una versión redactada en la aplicación antes de aprobarla, y cuándo (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('CREATE TABLE document_revision_check (id BINARY(16) NOT NULL, confirmed_at DATETIME DEFAULT NULL, revision_id BINARY(16) NOT NULL, teacher_id BINARY(16) NOT NULL, UNIQUE INDEX uq_document_revision_check_revision (revision_id), INDEX IDX_6B4D732041807E1D (teacher_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE document_revision_check ADD CONSTRAINT FK_6B4D73201DFA7C8F FOREIGN KEY (revision_id) REFERENCES document_revision (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE document_revision_check ADD CONSTRAINT FK_6B4D732041807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('DROP TABLE document_revision_check');
    }
}
