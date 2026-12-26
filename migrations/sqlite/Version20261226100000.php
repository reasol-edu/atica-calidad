<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One teacher takes over from another in an academic year: new table teacher_substitution (SQLite). It records what the substitute
 * inherited so exactly that is taken away when the substitution ends. Nothing existing changes.
 */
final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sustituciones entre docentes de un curso: tabla teacher_substitution (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('CREATE TABLE teacher_substitution (id BLOB NOT NULL, starts_on DATE NOT NULL, ended_on DATE DEFAULT NULL, inherited CLOB NOT NULL, created_at DATETIME NOT NULL, academic_year_id BLOB NOT NULL, replaced_id BLOB NOT NULL, substitute_id BLOB NOT NULL, created_by_id BLOB DEFAULT NULL, ended_by_id BLOB DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_5116FED2C54F3401 FOREIGN KEY (academic_year_id) REFERENCES academic_year (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5116FED252D75D25 FOREIGN KEY (replaced_id) REFERENCES teacher (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5116FED219ECAD51 FOREIGN KEY (substitute_id) REFERENCES teacher (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5116FED2B03A8386 FOREIGN KEY (created_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5116FED2F24AC4EF FOREIGN KEY (ended_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_teacher_substitution_year ON teacher_substitution (academic_year_id)');
        $this->addSql('CREATE INDEX idx_teacher_substitution_replaced ON teacher_substitution (replaced_id)');
        $this->addSql('CREATE INDEX idx_teacher_substitution_substitute ON teacher_substitution (substitute_id)');
        $this->addSql('CREATE INDEX IDX_5116FED2B03A8386 ON teacher_substitution (created_by_id)');
        $this->addSql('CREATE INDEX IDX_5116FED2F24AC4EF ON teacher_substitution (ended_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('DROP TABLE teacher_substitution');
    }
}
