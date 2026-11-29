<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cadena de integridad de los documentos, opcional: revision_seal (un eslabón por revisión puesta en vigor) y
 * revision_seal_timestamp (sellos de tiempo RFC 3161), y sus dos ajustes, desactivados: integrity.chain (global y por centro) e
 * integrity.tsa_url (global, vacío = sin sello de tiempo externo) (SQLite).
 */
final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cadena de integridad opcional: tablas revision_seal y revision_seal_timestamp, ajustes integrity.chain e integrity.tsa_url (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('CREATE TABLE revision_seal (id BLOB NOT NULL, sequence INTEGER NOT NULL, document_id BLOB NOT NULL, revision_id BLOB NOT NULL, payload CLOB NOT NULL, prev_hash VARCHAR(64) NOT NULL, hash VARCHAR(64) NOT NULL, sealed_at DATETIME NOT NULL, centre_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_A2F51CCF463CD7C3 FOREIGN KEY (centre_id) REFERENCES educational_centre (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_revision_seal_revision ON revision_seal (revision_id)');
        $this->addSql('CREATE UNIQUE INDEX uq_revision_seal_sequence ON revision_seal (centre_id, sequence)');
        $this->addSql('CREATE INDEX IDX_A2F51CCF463CD7C3 ON revision_seal (centre_id)');
        $this->addSql('CREATE TABLE revision_seal_timestamp (id BLOB NOT NULL, sequence INTEGER NOT NULL, hash VARCHAR(64) NOT NULL, token BLOB NOT NULL, tsa_url VARCHAR(255) NOT NULL, stamped_at DATETIME NOT NULL, centre_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_4CB57B03463CD7C3 FOREIGN KEY (centre_id) REFERENCES educational_centre (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_revision_seal_timestamp_centre ON revision_seal_timestamp (centre_id, sequence)');
        $this->addSql('CREATE INDEX IDX_4CB57B03463CD7C3 ON revision_seal_timestamp (centre_id)');
        // The ids as 16 raw bytes (hex blob literals), the way Doctrine's uuid type stores them on SQLite.
        $this->addSql("INSERT INTO setting_definition (id, key, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
            (X'e806b888678d32e9c2e6511b47be2045', 'integrity.chain', 'boolean', 'false', 1, 1, 0, NULL, NULL, NULL, 'settings.category.documents', 8, 30),
            (X'09d7445430d24e7ba0dbfc7c93b8dc2d', 'integrity.tsa_url', 'string', '', 1, 0, 0, NULL, 255, NULL, 'settings.category.documents', 8, 40)
        ");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        foreach (['global_setting_value', 'centre_setting_value', 'teacher_setting_value'] as $table) {
            $this->addSql("DELETE FROM {$table} WHERE definition_id IN (SELECT id FROM setting_definition WHERE key IN ('integrity.chain', 'integrity.tsa_url'))");
        }
        $this->addSql("DELETE FROM setting_definition WHERE key IN ('integrity.chain', 'integrity.tsa_url')");
        $this->addSql('DROP TABLE revision_seal_timestamp');
        $this->addSql('DROP TABLE revision_seal');
    }
}
