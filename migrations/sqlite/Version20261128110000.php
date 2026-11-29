<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Doctrine\Migration\ActivitySlotBackfill;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Entregas de las actividades, segunda parte: cada formulario, cada documento entregado y cada tarea hecha que ya existía pasa a
 * apuntar a su slot (ActivitySlotBackfill: lo que no puede identificarse se queda sin él y se cuenta), y se retiran las columnas de
 * texto que los identificaban — form_submission.slot_key, document.slot_combination, activity_completion.combination —. Un formulario
 * pasa a ser único por slot (SQLite).
 *
 * Sin reconstruir ninguna tabla (reconstruirlas borra en cascada lo que cuelga de ellas): ALTER TABLE … DROP COLUMN (SQLite 3.35+),
 * después de retirar el índice que nombraba slot_key. form_submission.activity_slot_id sigue admitiendo NULL por lo mismo: hacerlo
 * NOT NULL exigiría reconstruir la tabla. Al deshacerla vuelven las columnas; slot_key se rellena desde su slot, las combinaciones
 * quedan vacías.
 */
final class Version20261128110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entregas de las actividades: los datos existentes pasan a sus slots y se retiran slot_key, slot_combination y combination (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        if (ActivitySlotBackfill::isPlannable($this->connection)) {
            $plan = ActivitySlotBackfill::plan($this->connection);
            foreach ($plan->statements() as $statement) {
                $this->addSql($statement['sql'], $statement['params'], $statement['types']);
            }
            $this->write(\sprintf('Sin slot: %d formularios, %d documentos, %d tareas hechas (nombraban algo que ya no existe).', $plan->skipped['forms'], $plan->skipped['documents'], $plan->skipped['completions']));
        } else {
            $this->write('Simulación: el enlace de las entregas existentes con su slot se calcula al ejecutarse de verdad (las tablas las crea la migración anterior).');
        }

        $this->addSql('DROP INDEX uq_form_submission_slot');
        $this->addSql('DROP INDEX IDX_D2C2166759B7677C');
        $this->addSql('CREATE UNIQUE INDEX uq_form_submission_slot ON form_submission (activity_slot_id)');
        $this->addSql('ALTER TABLE form_submission DROP COLUMN slot_key');
        $this->addSql('ALTER TABLE document DROP COLUMN slot_combination');
        $this->addSql('ALTER TABLE activity_completion DROP COLUMN combination');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('ALTER TABLE activity_completion ADD COLUMN combination VARCHAR(400) DEFAULT NULL');
        $this->addSql('ALTER TABLE document ADD COLUMN slot_combination VARCHAR(400) DEFAULT NULL');
        $this->addSql("ALTER TABLE form_submission ADD COLUMN slot_key VARCHAR(400) NOT NULL DEFAULT ''");
        $this->addSql('UPDATE form_submission SET slot_key = COALESCE((SELECT s.slot_key FROM activity_slot s WHERE s.id = form_submission.activity_slot_id), HEX(form_submission.id))');
        $this->addSql('DROP INDEX uq_form_submission_slot');
        $this->addSql('CREATE INDEX IDX_D2C2166759B7677C ON form_submission (activity_slot_id)');
        $this->addSql('CREATE UNIQUE INDEX uq_form_submission_slot ON form_submission (activity_id, slot_key, cycle_year)');
    }
}
