<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Los plazos de las actividades (y los de cada elemento de su lista) con un día que su mes no tiene —el formulario admitía del 1 al 31
 * en cualquier mes— pasan al último día real del mes: el 31 de abril, que caía el 1 de mayo, queda en el 30 de abril, y el 29, 30 o 31
 * de febrero en el 28 (una fecha que existe todos los años). down() no deshace el ajuste: el día original no se guarda (PostgreSQL).
 */
final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Plazos de actividades con un día que su mes no tiene: al último día real del mes (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        foreach (['activity', 'activity_list_item_deadline'] as $table) {
            foreach (['start', 'end'] as $end) {
                $this->addSql("UPDATE {$table} SET {$end}_day = 28 WHERE {$end}_month = 2 AND {$end}_day > 28");
                $this->addSql("UPDATE {$table} SET {$end}_day = 30 WHERE {$end}_month IN (4, 6, 9, 11) AND {$end}_day > 30");
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');
        // Nothing to undo: the impossible day each row had is not kept.
    }
}
