<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cadena de integridad de los documentos, opcional: revision_seal (un eslabón por revisión puesta en vigor) y
 * revision_seal_timestamp (sellos de tiempo RFC 3161), y sus dos ajustes, desactivados: integrity.chain (global y por centro) e
 * integrity.tsa_url (global, vacío = sin sello de tiempo externo) (PostgreSQL).
 */
final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cadena de integridad opcional: tablas revision_seal y revision_seal_timestamp, ajustes integrity.chain e integrity.tsa_url (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('CREATE TABLE revision_seal (id UUID NOT NULL, sequence INT NOT NULL, document_id UUID NOT NULL, revision_id UUID NOT NULL, payload TEXT NOT NULL, prev_hash VARCHAR(64) NOT NULL, hash VARCHAR(64) NOT NULL, sealed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, centre_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_revision_seal_revision ON revision_seal (revision_id)');
        $this->addSql('CREATE UNIQUE INDEX uq_revision_seal_sequence ON revision_seal (centre_id, sequence)');
        $this->addSql('CREATE INDEX IDX_A2F51CCF463CD7C3 ON revision_seal (centre_id)');
        $this->addSql('CREATE TABLE revision_seal_timestamp (id UUID NOT NULL, sequence INT NOT NULL, hash VARCHAR(64) NOT NULL, token BYTEA NOT NULL, tsa_url VARCHAR(255) NOT NULL, stamped_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, centre_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_revision_seal_timestamp_centre ON revision_seal_timestamp (centre_id, sequence)');
        $this->addSql('CREATE INDEX IDX_4CB57B03463CD7C3 ON revision_seal_timestamp (centre_id)');
        $this->addSql('ALTER TABLE revision_seal ADD CONSTRAINT FK_A2F51CCF463CD7C3 FOREIGN KEY (centre_id) REFERENCES educational_centre (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE revision_seal_timestamp ADD CONSTRAINT FK_4CB57B03463CD7C3 FOREIGN KEY (centre_id) REFERENCES educational_centre (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql(<<<'SQL'
            INSERT INTO setting_definition (id, key, type, default_value, global_scope, centre_scope, teacher_scope, min_value, max_value, choices, category, category_order, position) VALUES
                (gen_random_uuid(), 'integrity.chain', 'boolean', 'false', TRUE, TRUE, FALSE, NULL, NULL, NULL, 'settings.category.documents', 8, 30),
                (gen_random_uuid(), 'integrity.tsa_url', 'string', '', TRUE, FALSE, FALSE, NULL, 255, NULL, 'settings.category.documents', 8, 40)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        foreach (['global_setting_value', 'centre_setting_value', 'teacher_setting_value'] as $table) {
            $this->addSql("DELETE FROM {$table} WHERE definition_id IN (SELECT id FROM setting_definition WHERE key IN ('integrity.chain', 'integrity.tsa_url'))");
        }
        $this->addSql("DELETE FROM setting_definition WHERE key IN ('integrity.chain', 'integrity.tsa_url')");
        $this->addSql('DROP TABLE revision_seal_timestamp');
        $this->addSql('DROP TABLE revision_seal');
    }
}
