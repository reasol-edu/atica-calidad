<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * La categoría «Mantenimiento» de los ajustes compartía el orden 5 con «Visualización»: los ajustes se ordenan por (orden de categoría,
 * posición), así que las dos se intercalaban y «Mantenimiento» salía duplicada en los ajustes globales (con el mismo ancla dos veces).
 * Pasa al orden 4, que no usa nadie: queda justo antes de «Visualización» (el modo mantenimiento ya salía el primero) (PostgreSQL).
 */
final class Version20261214110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Categoría de ajustes «Mantenimiento» con orden propio (4), para que no se intercale con «Visualización» (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql("UPDATE setting_definition SET category_order = 4 WHERE category = 'settings.category.maintenance'");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql("UPDATE setting_definition SET category_order = 5 WHERE category = 'settings.category.maintenance'");
    }
}
