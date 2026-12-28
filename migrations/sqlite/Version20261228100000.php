<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajuste «Mostrar la bienvenida en el Inicio» (display.welcome): la tarjeta con las tres cosas básicas, que cada docente cierra con
 * «Entendido». Es solo del docente: cerrarla guarda aquí «no» y se puede volver a mostrar desde sus ajustes (SQLite).
 */
final class Version20261228100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajuste display.welcome «Mostrar la bienvenida en el Inicio» (sí/no, por docente) (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        // The id as 16 raw bytes (a hex blob literal), the way Doctrine's uuid type stores it on SQLite.
        $this->addSql("INSERT INTO setting_definition (id, key, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
            (X'4d96595de125faa382e2f5ae6b38f70c', 'display.welcome', 'boolean', 'true', 0, 0, 1, NULL, NULL, NULL, 'settings.category.display', 5, 30)
        ");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SqlitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql("DELETE FROM teacher_setting_value WHERE definition_id IN (SELECT id FROM setting_definition WHERE key = 'display.welcome')");
        $this->addSql("DELETE FROM setting_definition WHERE key = 'display.welcome'");
    }
}
