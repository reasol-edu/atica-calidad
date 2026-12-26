<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One teacher takes over from another in an academic year: new table teacher_substitution (MySQL/MariaDB). It records what the substitute
 * inherited so exactly that is taken away when the substitution ends. Nothing existing changes.
 */
final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sustituciones entre docentes de un curso: tabla teacher_substitution (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('CREATE TABLE teacher_substitution (id BINARY(16) NOT NULL, starts_on DATE NOT NULL, ended_on DATE DEFAULT NULL, inherited JSON NOT NULL, created_at DATETIME NOT NULL, academic_year_id BINARY(16) NOT NULL, replaced_id BINARY(16) NOT NULL, substitute_id BINARY(16) NOT NULL, created_by_id BINARY(16) DEFAULT NULL, ended_by_id BINARY(16) DEFAULT NULL, INDEX idx_teacher_substitution_year (academic_year_id), INDEX idx_teacher_substitution_replaced (replaced_id), INDEX idx_teacher_substitution_substitute (substitute_id), INDEX IDX_5116FED2B03A8386 (created_by_id), INDEX IDX_5116FED2F24AC4EF (ended_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED2C54F3401 FOREIGN KEY (academic_year_id) REFERENCES academic_year (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED252D75D25 FOREIGN KEY (replaced_id) REFERENCES teacher (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED219ECAD51 FOREIGN KEY (substitute_id) REFERENCES teacher (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED2B03A8386 FOREIGN KEY (created_by_id) REFERENCES teacher (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE teacher_substitution ADD CONSTRAINT FK_5116FED2F24AC4EF FOREIGN KEY (ended_by_id) REFERENCES teacher (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('DROP TABLE teacher_substitution');
    }
}
