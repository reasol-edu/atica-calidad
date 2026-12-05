<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Ajuste global «Avisar de versiones nuevas», desactivado: consulta un servicio externo (las releases de GitHub) (SQLite). */
final class Version20261205100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajuste global updates.check_enabled «Avisar de versiones nuevas», desactivado por defecto (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        // The id as 16 raw bytes (a hex blob literal), the way Doctrine's uuid type stores it on SQLite.
        $this->addSql("INSERT INTO setting_definition (id, key, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
            (X'0ac37a1f9c97460cb576cec1512a9b6e', 'updates.check_enabled', 'boolean', 'false', 1, 0, 0, NULL, NULL, NULL, 'settings.category.maintenance', 5, 20)
        ");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql("DELETE FROM global_setting_value WHERE definition_id IN (SELECT id FROM setting_definition WHERE key = 'updates.check_enabled')");
        $this->addSql("DELETE FROM setting_definition WHERE key = 'updates.check_enabled'");
    }
}
