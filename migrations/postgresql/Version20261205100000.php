<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Ajuste global «Avisar de versiones nuevas», desactivado: consulta un servicio externo (las releases de GitHub) (PostgreSQL). */
final class Version20261205100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajuste global updates.check_enabled «Avisar de versiones nuevas», desactivado por defecto (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql(<<<'SQL'
            INSERT INTO setting_definition (id, key, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
                (gen_random_uuid(), 'updates.check_enabled', 'boolean', 'false', TRUE, FALSE, FALSE, NULL, NULL, NULL, 'settings.category.maintenance', 5, 20)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql("DELETE FROM global_setting_value WHERE definition_id IN (SELECT id FROM setting_definition WHERE key = 'updates.check_enabled')");
        $this->addSql("DELETE FROM setting_definition WHERE key = 'updates.check_enabled'");
    }
}
