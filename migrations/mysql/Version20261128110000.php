<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\Migration\ActivitySlotBackfill;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Entregas de las actividades, segunda parte: cada formulario, cada documento entregado y cada tarea hecha que ya existía pasa a
 * apuntar a su slot (ActivitySlotBackfill: lo que no puede identificarse se queda sin él y se cuenta), y se retiran las columnas de
 * texto que los identificaban — form_submission.slot_key, document.slot_combination, activity_completion.combination —. Un formulario
 * pasa a ser único por slot (MySQL/MariaDB).
 *
 * Al deshacerla vuelven las columnas; slot_key se rellena desde su slot, las combinaciones quedan vacías.
 */
final class Version20261128110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entregas de las actividades: los datos existentes pasan a sus slots y se retiran slot_key, slot_combination y combination (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL o MariaDB.');

        if (ActivitySlotBackfill::isPlannable($this->connection)) {
            $plan = ActivitySlotBackfill::plan($this->connection);
            foreach ($plan->statements() as $statement) {
                $this->addSql($statement['sql'], $statement['params'], $statement['types']);
            }
            $this->write(\sprintf('Sin slot: %d formularios, %d documentos, %d tareas hechas (nombraban algo que ya no existe).', $plan->skipped['forms'], $plan->skipped['documents'], $plan->skipped['completions']));
        } else {
            $this->write('Simulación: el enlace de las entregas existentes con su slot se calcula al ejecutarse de verdad (las tablas las crea la migración anterior).');
        }

        $this->addSql('DROP INDEX uq_form_submission_slot ON form_submission');
        $this->addSql('CREATE UNIQUE INDEX uq_form_submission_slot ON form_submission (activity_slot_id)');
        $this->addSql('DROP INDEX IDX_D2C2166759B7677C ON form_submission');
        $this->addSql('ALTER TABLE form_submission DROP slot_key');
        $this->addSql('ALTER TABLE document DROP slot_combination');
        $this->addSql('ALTER TABLE activity_completion DROP combination');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL o MariaDB.');

        $this->addSql('ALTER TABLE activity_completion ADD combination VARCHAR(400) DEFAULT NULL');
        $this->addSql('ALTER TABLE document ADD slot_combination VARCHAR(400) DEFAULT NULL');
        $this->addSql("ALTER TABLE form_submission ADD slot_key VARCHAR(400) NOT NULL DEFAULT ''");
        $this->addSql('UPDATE form_submission f LEFT JOIN activity_slot s ON s.id = f.activity_slot_id SET f.slot_key = COALESCE(s.slot_key, HEX(f.id))');
        $this->addSql('ALTER TABLE form_submission ALTER slot_key DROP DEFAULT');
        $this->addSql('CREATE INDEX IDX_D2C2166759B7677C ON form_submission (activity_slot_id)');
        $this->addSql('DROP INDEX uq_form_submission_slot ON form_submission');
        $this->addSql('CREATE UNIQUE INDEX uq_form_submission_slot ON form_submission (activity_id, slot_key, cycle_year)');
    }
}
