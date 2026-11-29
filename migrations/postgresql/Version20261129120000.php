<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Verificación en dos pasos, opcional: secreto, fecha de activación y códigos de recuperación del docente, y el ajuste security.two_factor, desactivado (PostgreSQL). */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Verificación en dos pasos opcional: columnas totp_secret, totp_enabled_at y backup_codes de teacher, ajuste security.two_factor (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('ALTER TABLE teacher ADD totp_secret VARCHAR(128) DEFAULT NULL');
        $this->addSql('ALTER TABLE teacher ADD totp_enabled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE teacher ADD backup_codes JSON DEFAULT NULL');
        $this->addSql(<<<'SQL'
            INSERT INTO setting_definition (id, key, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
                (gen_random_uuid(), 'security.two_factor', 'choice', 'off', TRUE, FALSE, FALSE, NULL, NULL, 'off,optional,required_admins', 'settings.category.security', 25, 20)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        foreach (['global_setting_value', 'centre_setting_value', 'teacher_setting_value'] as $table) {
            $this->addSql("DELETE FROM {$table} WHERE definition_id IN (SELECT id FROM setting_definition WHERE key = 'security.two_factor')");
        }
        $this->addSql("DELETE FROM setting_definition WHERE key = 'security.two_factor'");
        $this->addSql('ALTER TABLE teacher DROP totp_secret');
        $this->addSql('ALTER TABLE teacher DROP totp_enabled_at');
        $this->addSql('ALTER TABLE teacher DROP backup_codes');
    }
}
