<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cadena de integridad de los documentos, opcional: revision_seal (un eslabón por revisión puesta en vigor) y
 * revision_seal_timestamp (sellos de tiempo RFC 3161), y sus dos ajustes, desactivados: integrity.chain (global y por centro) e
 * integrity.tsa_url (global, vacío = sin sello de tiempo externo) (MySQL/MariaDB).
 */
final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cadena de integridad opcional: tablas revision_seal y revision_seal_timestamp, ajustes integrity.chain e integrity.tsa_url (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL o MariaDB.');

        $this->addSql('CREATE TABLE revision_seal (id BINARY(16) NOT NULL, sequence INT NOT NULL, document_id BINARY(16) NOT NULL, revision_id BINARY(16) NOT NULL, payload LONGTEXT NOT NULL, prev_hash VARCHAR(64) NOT NULL, hash VARCHAR(64) NOT NULL, sealed_at DATETIME NOT NULL, centre_id BINARY(16) NOT NULL, INDEX idx_revision_seal_revision (revision_id), UNIQUE INDEX uq_revision_seal_sequence (centre_id, sequence), INDEX IDX_A2F51CCF463CD7C3 (centre_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE revision_seal_timestamp (id BINARY(16) NOT NULL, sequence INT NOT NULL, hash VARCHAR(64) NOT NULL, token LONGBLOB NOT NULL, tsa_url VARCHAR(255) NOT NULL, stamped_at DATETIME NOT NULL, centre_id BINARY(16) NOT NULL, INDEX idx_revision_seal_timestamp_centre (centre_id, sequence), INDEX IDX_4CB57B03463CD7C3 (centre_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE revision_seal ADD CONSTRAINT FK_A2F51CCF463CD7C3 FOREIGN KEY (centre_id) REFERENCES educational_centre (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE revision_seal_timestamp ADD CONSTRAINT FK_4CB57B03463CD7C3 FOREIGN KEY (centre_id) REFERENCES educational_centre (id) ON DELETE CASCADE');
        $this->addSql(<<<'SQL'
            INSERT INTO setting_definition (id, `key`, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
                (UNHEX(REPLACE(UUID(), '-', '')), 'integrity.chain', 'boolean', 'false', 1, 1, 0, NULL, NULL, NULL, 'settings.category.documents', 8, 30),
                (UNHEX(REPLACE(UUID(), '-', '')), 'integrity.tsa_url', 'string', '', 1, 0, 0, NULL, 255, NULL, 'settings.category.documents', 8, 40)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL o MariaDB.');

        foreach (['global_setting_value', 'centre_setting_value', 'teacher_setting_value'] as $table) {
            $this->addSql("DELETE FROM {$table} WHERE definition_id IN (SELECT id FROM setting_definition WHERE `key` IN ('integrity.chain', 'integrity.tsa_url'))");
        }
        $this->addSql("DELETE FROM setting_definition WHERE `key` IN ('integrity.chain', 'integrity.tsa_url')");
        $this->addSql('DROP TABLE revision_seal_timestamp');
        $this->addSql('DROP TABLE revision_seal');
    }
}
