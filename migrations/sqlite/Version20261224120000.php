<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un indicador calculado desde documentos puede contar también las entregas de otras actividades del mismo modelo: tabla de unión nueva
 * (SQLite). Los indicadores que ya había siguen contando solo su actividad.
 */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Otras actividades que alimentan un indicador calculado desde documentos (SQLite)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('CREATE TABLE indicator_form_source_activity (indicator_form_source_id BLOB NOT NULL, activity_id BLOB NOT NULL, PRIMARY KEY (indicator_form_source_id, activity_id), CONSTRAINT FK_43AD1550F9FA981E FOREIGN KEY (indicator_form_source_id) REFERENCES indicator_form_source (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_43AD155081C06096 FOREIGN KEY (activity_id) REFERENCES activity (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_43AD1550F9FA981E ON indicator_form_source_activity (indicator_form_source_id)');
        $this->addSql('CREATE INDEX IDX_43AD155081C06096 ON indicator_form_source_activity (activity_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, 'Esta migración sólo puede ejecutarse en SQLite.');

        $this->addSql('DROP TABLE indicator_form_source_activity');
    }
}
