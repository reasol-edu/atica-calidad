<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Verificación en dos pasos, opcional: secreto, fecha de activación y códigos de recuperación del docente, y el ajuste
 * security.two_factor, desactivado (SQLite). Columnas añadidas con ADD COLUMN (admiten NULL), sin reconstruir teacher.
 */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Verificación en dos pasos opcional: columnas totp_secret, totp_enabled_at y backup_codes de teacher, ajuste security.two_factor (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('ALTER TABLE teacher ADD COLUMN totp_secret VARCHAR(128) DEFAULT NULL');
        $this->addSql('ALTER TABLE teacher ADD COLUMN totp_enabled_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE teacher ADD COLUMN backup_codes CLOB DEFAULT NULL');
        // The id as 16 raw bytes (a hex blob literal), the way Doctrine's uuid type stores it on SQLite.
        $this->addSql("INSERT INTO setting_definition (id, key, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
            (X'85284801961c480ac868926555a71193', 'security.two_factor', 'choice', 'off', 1, 0, 0, NULL, NULL, 'off,optional,required_admins', 'settings.category.security', 25, 20)
        ");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        foreach (['global_setting_value', 'centre_setting_value', 'teacher_setting_value'] as $table) {
            $this->addSql("DELETE FROM {$table} WHERE definition_id IN (SELECT id FROM setting_definition WHERE key = 'security.two_factor')");
        }
        $this->addSql("DELETE FROM setting_definition WHERE key = 'security.two_factor'");
        $this->addSql('ALTER TABLE teacher DROP COLUMN totp_secret');
        $this->addSql('ALTER TABLE teacher DROP COLUMN totp_enabled_at');
        $this->addSql('ALTER TABLE teacher DROP COLUMN backup_codes');
    }
}
