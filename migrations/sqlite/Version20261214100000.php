<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajuste «Tema de la aplicación» (display.theme): según el dispositivo, claro u oscuro. La plataforma fija el valor por defecto
 * (global) y cada docente puede elegir el suyo (SQLite).
 */
final class Version20261214100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajuste display.theme «Tema de la aplicación» (según el dispositivo, claro u oscuro; global y por docente) (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        // The id as 16 raw bytes (a hex blob literal), the way Doctrine's uuid type stores it on SQLite.
        $this->addSql("INSERT INTO setting_definition (id, key, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
            (X'3015937ac07140269f592cf4ff65a6de', 'display.theme', 'choice', 'system', 1, 0, 1, NULL, NULL, 'system,light,dark', 'settings.category.display', 5, 20)
        ");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        foreach (['global_setting_value', 'teacher_setting_value'] as $table) {
            $this->addSql("DELETE FROM {$table} WHERE definition_id IN (SELECT id FROM setting_definition WHERE key = 'display.theme')");
        }
        $this->addSql("DELETE FROM setting_definition WHERE key = 'display.theme'");
    }
}
