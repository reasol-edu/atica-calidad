<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Entregas de las actividades: la identidad de cada una (quién la debe, su elemento, su combinación y su curso) pasa a una tabla
 * propia, activity_slot (con sus valores en activity_slot_value), con claves foráneas reales; documentos y formularios apuntan a
 * ella. La combinación de una tarea marcada como hecha pasa a activity_completion_value (una tarea hecha no es un slot: puede ser de
 * un docente sin perfil, y una sin elemento cubre todos los de su dueño). Esta migración solo crea las tablas y las columnas; los datos se pasan en una posterior
 * (SQLite).
 *
 * Las columnas nuevas se añaden con ALTER TABLE … ADD COLUMN … REFERENCES (SQLite lo admite para una columna que puede ser NULL), sin
 * reconstruir document ni form_submission: reconstruirlas borra en cascada lo que cuelga de ellas.
 */
final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entregas de las actividades: tablas activity_slot y activity_slot_value, su columna en documentos y formularios, y los valores de las tareas hechas (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('CREATE TABLE activity_slot (id BLOB NOT NULL, cycle_year INTEGER NOT NULL, slot_key VARCHAR(300) NOT NULL, activity_id BLOB NOT NULL, profile_id BLOB NOT NULL, list_item_id BLOB DEFAULT NULL, element_id BLOB DEFAULT NULL, teacher_id BLOB DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_AFCAFBF581C06096 FOREIGN KEY (activity_id) REFERENCES activity (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AFCAFBF5CCFA12B8 FOREIGN KEY (profile_id) REFERENCES specific_profile (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AFCAFBF5CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AFCAFBF51F1F2A24 FOREIGN KEY (element_id) REFERENCES list_item (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_AFCAFBF541807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uq_activity_slot ON activity_slot (activity_id, cycle_year, slot_key)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF581C06096 ON activity_slot (activity_id)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF5CCFA12B8 ON activity_slot (profile_id)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF5CE208F53 ON activity_slot (list_item_id)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF51F1F2A24 ON activity_slot (element_id)');
        $this->addSql('CREATE INDEX IDX_AFCAFBF541807E1D ON activity_slot (teacher_id)');
        $this->addSql('CREATE TABLE activity_slot_value (id BLOB NOT NULL, position INTEGER NOT NULL, slot_id BLOB NOT NULL, list_item_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_2620497159E5119C FOREIGN KEY (slot_id) REFERENCES activity_slot (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_26204971CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uq_activity_slot_value ON activity_slot_value (slot_id, position)');
        $this->addSql('CREATE INDEX IDX_2620497159E5119C ON activity_slot_value (slot_id)');
        $this->addSql('CREATE INDEX IDX_26204971CE208F53 ON activity_slot_value (list_item_id)');
        $this->addSql('ALTER TABLE document ADD COLUMN activity_slot_id BLOB DEFAULT NULL CONSTRAINT FK_D8698A7659B7677C REFERENCES activity_slot (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX IDX_D8698A7659B7677C ON document (activity_slot_id)');
        $this->addSql('CREATE TABLE activity_completion_value (id BLOB NOT NULL, position INTEGER NOT NULL, completion_id BLOB NOT NULL, list_item_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_78620F80C7995787 FOREIGN KEY (completion_id) REFERENCES activity_completion (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_78620F80CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uq_activity_completion_value ON activity_completion_value (completion_id, position)');
        $this->addSql('CREATE INDEX IDX_78620F80C7995787 ON activity_completion_value (completion_id)');
        $this->addSql('CREATE INDEX IDX_78620F80CE208F53 ON activity_completion_value (list_item_id)');
        $this->addSql('ALTER TABLE form_submission ADD COLUMN activity_slot_id BLOB DEFAULT NULL CONSTRAINT FK_D2C2166759B7677C REFERENCES activity_slot (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX IDX_D2C2166759B7677C ON form_submission (activity_slot_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        // DROP COLUMN of a column with a foreign key needs SQLite 3.35+, which every supported build has.
        $this->addSql('DROP INDEX IDX_D2C2166759B7677C');
        $this->addSql('ALTER TABLE form_submission DROP COLUMN activity_slot_id');
        $this->addSql('DROP TABLE activity_completion_value');
        $this->addSql('DROP INDEX IDX_D8698A7659B7677C');
        $this->addSql('ALTER TABLE document DROP COLUMN activity_slot_id');
        $this->addSql('DROP TABLE activity_slot_value');
        $this->addSql('DROP TABLE activity_slot');
    }
}
