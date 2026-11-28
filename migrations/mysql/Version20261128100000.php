<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Entregas de las actividades: la identidad de cada una (quién la debe, su elemento, su combinación y su curso) pasa a una tabla
 * propia, activity_slot (con sus valores en activity_slot_value), con claves foráneas reales; documentos y formularios apuntan a
 * ella. La combinación de una tarea marcada como hecha pasa a activity_completion_value (una tarea hecha no es un slot: puede ser de
 * un docente sin perfil, y una sin elemento cubre todos los de su dueño). Esta migración solo crea las tablas y las columnas; los datos se pasan en una posterior
 * (MySQL/MariaDB).
 */
final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entregas de las actividades: tablas activity_slot y activity_slot_value, su columna en documentos y formularios, y los valores de las tareas hechas (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('CREATE TABLE activity_slot (id BINARY(16) NOT NULL, cycle_year INT NOT NULL, slot_key VARCHAR(300) NOT NULL, activity_id BINARY(16) NOT NULL, profile_id BINARY(16) NOT NULL, list_item_id BINARY(16) DEFAULT NULL, element_id BINARY(16) DEFAULT NULL, teacher_id BINARY(16) DEFAULT NULL, UNIQUE INDEX uq_activity_slot (activity_id, cycle_year, slot_key), INDEX IDX_AFCAFBF581C06096 (activity_id), INDEX IDX_AFCAFBF5CCFA12B8 (profile_id), INDEX IDX_AFCAFBF5CE208F53 (list_item_id), INDEX IDX_AFCAFBF51F1F2A24 (element_id), INDEX IDX_AFCAFBF541807E1D (teacher_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE activity_slot_value (id BINARY(16) NOT NULL, position INT NOT NULL, slot_id BINARY(16) NOT NULL, list_item_id BINARY(16) NOT NULL, UNIQUE INDEX uq_activity_slot_value (slot_id, position), INDEX IDX_2620497159E5119C (slot_id), INDEX IDX_26204971CE208F53 (list_item_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF581C06096 FOREIGN KEY (activity_id) REFERENCES activity (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF5CCFA12B8 FOREIGN KEY (profile_id) REFERENCES specific_profile (id)');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF5CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id)');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF51F1F2A24 FOREIGN KEY (element_id) REFERENCES list_item (id)');
        $this->addSql('ALTER TABLE activity_slot ADD CONSTRAINT FK_AFCAFBF541807E1D FOREIGN KEY (teacher_id) REFERENCES teacher (id)');
        $this->addSql('ALTER TABLE activity_slot_value ADD CONSTRAINT FK_2620497159E5119C FOREIGN KEY (slot_id) REFERENCES activity_slot (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE activity_slot_value ADD CONSTRAINT FK_26204971CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id)');
        $this->addSql('ALTER TABLE document ADD activity_slot_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE document ADD CONSTRAINT FK_D8698A7659B7677C FOREIGN KEY (activity_slot_id) REFERENCES activity_slot (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_D8698A7659B7677C ON document (activity_slot_id)');
        $this->addSql('CREATE TABLE activity_completion_value (id BINARY(16) NOT NULL, position INT NOT NULL, completion_id BINARY(16) NOT NULL, list_item_id BINARY(16) NOT NULL, UNIQUE INDEX uq_activity_completion_value (completion_id, position), INDEX IDX_78620F80C7995787 (completion_id), INDEX IDX_78620F80CE208F53 (list_item_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE activity_completion_value ADD CONSTRAINT FK_78620F80C7995787 FOREIGN KEY (completion_id) REFERENCES activity_completion (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE activity_completion_value ADD CONSTRAINT FK_78620F80CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id)');
        $this->addSql('ALTER TABLE form_submission ADD activity_slot_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE form_submission ADD CONSTRAINT FK_D2C2166759B7677C FOREIGN KEY (activity_slot_id) REFERENCES activity_slot (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_D2C2166759B7677C ON form_submission (activity_slot_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE form_submission DROP FOREIGN KEY FK_D2C2166759B7677C');
        $this->addSql('DROP INDEX IDX_D2C2166759B7677C ON form_submission');
        $this->addSql('ALTER TABLE form_submission DROP activity_slot_id');
        $this->addSql('ALTER TABLE activity_completion_value DROP FOREIGN KEY FK_78620F80C7995787');
        $this->addSql('ALTER TABLE activity_completion_value DROP FOREIGN KEY FK_78620F80CE208F53');
        $this->addSql('DROP TABLE activity_completion_value');
        $this->addSql('ALTER TABLE document DROP FOREIGN KEY FK_D8698A7659B7677C');
        $this->addSql('DROP INDEX IDX_D8698A7659B7677C ON document');
        $this->addSql('ALTER TABLE document DROP activity_slot_id');
        $this->addSql('ALTER TABLE activity_slot_value DROP FOREIGN KEY FK_2620497159E5119C');
        $this->addSql('ALTER TABLE activity_slot_value DROP FOREIGN KEY FK_26204971CE208F53');
        $this->addSql('DROP TABLE activity_slot_value');
        $this->addSql('ALTER TABLE activity_slot DROP FOREIGN KEY FK_AFCAFBF581C06096');
        $this->addSql('ALTER TABLE activity_slot DROP FOREIGN KEY FK_AFCAFBF5CCFA12B8');
        $this->addSql('ALTER TABLE activity_slot DROP FOREIGN KEY FK_AFCAFBF5CE208F53');
        $this->addSql('ALTER TABLE activity_slot DROP FOREIGN KEY FK_AFCAFBF51F1F2A24');
        $this->addSql('ALTER TABLE activity_slot DROP FOREIGN KEY FK_AFCAFBF541807E1D');
        $this->addSql('DROP TABLE activity_slot');
    }
}
