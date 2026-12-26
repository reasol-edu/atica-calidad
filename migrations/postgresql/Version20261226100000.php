<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One teacher takes over from another in an academic year: new table teacher_substitution (PostgreSQL). It records what the substitute
 * inherited so exactly that is taken away when the substitution ends. Nothing existing changes.
 */
final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sustituciones entre docentes de un curso: tabla teacher_substitution (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('CREATE TABLE teacher_substitution (id UUID NOT NULL, starts_on DATE NOT NULL, ended_on DATE DEFAULT NULL, inherited JSON NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, academic_year_id UUID NOT NULL, replaced_id UUID NOT NULL, substitute_id UUID NOT NULL, created_by_id UUID DEFAULT NULL, ended_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_teacher_substitution_year ON teacher_substitution (academic_year_id)');
        $this->addSql('CREATE INDEX idx_teacher_substitution_replaced ON teacher_substitution (replaced_id)');
        $this->addSql('CREATE INDEX idx_teacher_substitution_substitute ON teacher_substitution (substitute_id)');
        $this->addSql('CREATE INDEX IDX_5116FED2B03A8386 ON teacher_substitution (created_by_id)');
        $this->addSql('CREATE INDEX IDX_5116FED2F24AC4EF ON teacher_substitution (ended_by_id)');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED2C54F3401 FOREIGN KEY (academic_year_id) REFERENCES academic_year (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED252D75D25 FOREIGN KEY (replaced_id) REFERENCES teacher (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED219ECAD51 FOREIGN KEY (substitute_id) REFERENCES teacher (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED2B03A8386 FOREIGN KEY (created_by_id) REFERENCES teacher (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED2F24AC4EF FOREIGN KEY (ended_by_id) REFERENCES teacher (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('DROP TABLE teacher_substitution');
    }
}
