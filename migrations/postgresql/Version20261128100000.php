<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Entregas de las actividades: la identidad de cada una (quién la debe, su elemento, su combinación y su curso) pasa a una tabla
 * propia, activity_slot (con sus valores en activity_slot_value), con claves foráneas reales; documentos, tareas marcadas como
 * hechas y formularios apuntan a ella. Esta migración solo crea las tablas y las columnas; los datos se pasan en una posterior
 * (PostgreSQL).
 */
final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entregas de las actividades: tablas activity_slot y activity_slot_value, y su columna en documentos, tareas hechas y formularios (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('CREATE TABLE activity_slot (id UUID NOT NULL, cycle_year INT NOT NULL, slot_key VARCHAR(300) NOT NULL, activity_id UUID NOT NULL, profile_id UUID NOT NULL, list_item_id UUID DEFAULT NULL, element_id UUID DEFAULT NULL, teacher_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_activity_slot ON activity_slot (activity_id, cycle_year, slot_key)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF581C06096 ON activity_slot (activity_id)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF5CCFA12B8 ON activity_slot (profile_id)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF5CE208F53 ON activity_slot (list_item_id)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF51F1F2A24 ON activity_slot (element_id)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF541807E1D ON activity_slot (teacher_id)');
        $this->addSql('CREATE TABLE activity_slot_value (id UUID NOT NULL, position INT NOT NULL, slot_id UUID NOT NULL, list_item_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_activity_slot_value ON activity_slot_value (slot_id, position)');
        $this->addSql('CREATE INDEX IDX_2620497159E5119C ON activity_slot_value (slot_id)');
        $this->addSql('CREATE INDEX IDX_26204971CE208F53 ON activity_slot_value (list_item_id)');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF581C06096 FOREIGN KEY (activity_id) REFERENCES activity (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF5CCFA12B8 FOREIGN KEY (profile_id) REFERENCES specific_profile (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF5CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF51F1F2A24 FOREIGN KEY (element_id) REFERENCES list_item (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF541807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE activity_slot_value ADD CONSTRAINT FK_2620497159E5119C FOREIGN KEY (slot_id) REFERENCES activity_slot (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE activity_slot_value ADD CONSTRAINT FK_26204971CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE document ADD activity_slot_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE document ADD CONSTRAINT FK_D8698A7659B7677C FOREIGN KEY (activity_slot_id) REFERENCES activity_slot (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_D8698A7659B7677C ON document (activity_slot_id)');
        $this->addSql('ALTER TABLE activity_completion ADD activity_slot_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE activity_completion ADD CONSTRAINT FK_6D34097659B7677C FOREIGN KEY (activity_slot_id) REFERENCES activity_slot (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_6D34097659B7677C ON activity_completion (activity_slot_id)');
        $this->addSql('ALTER TABLE form_submission ADD activity_slot_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE form_submission ADD CONSTRAINT FK_D2C2166759B7677C FOREIGN KEY (activity_slot_id) REFERENCES activity_slot (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_D2C2166759B7677C ON form_submission (activity_slot_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('ALTER TABLE form_submission DROP CONSTRAINT FK_D2C2166759B7677C');
        $this->addSql('DROP INDEX IDX_D2C2166759B7677C');
        $this->addSql('ALTER TABLE form_submission DROP activity_slot_id');
        $this->addSql('ALTER TABLE activity_completion DROP CONSTRAINT FK_6D34097659B7677C');
        $this->addSql('DROP INDEX IDX_6D34097659B7677C');
        $this->addSql('ALTER TABLE activity_completion DROP activity_slot_id');
        $this->addSql('ALTER TABLE document DROP CONSTRAINT FK_D8698A7659B7677C');
        $this->addSql('DROP INDEX IDX_D8698A7659B7677C');
        $this->addSql('ALTER TABLE document DROP activity_slot_id');
        $this->addSql('DROP TABLE activity_slot_value');
        $this->addSql('DROP TABLE activity_slot');
    }
}
