<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un indicador calculado desde documentos puede contar también las entregas de otras actividades del mismo modelo: tabla de unión nueva
 * (MySQL/MariaDB). Los indicadores que ya había siguen contando solo su actividad.
 */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Otras actividades que alimentan un indicador calculado desde documentos (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('CREATE TABLE indicator_form_source_activity (indicator_form_source_id BINARY(16) NOT NULL, activity_id BINARY(16) NOT NULL, INDEX IDX_43AD1550F9FA981E (indicator_form_source_id), INDEX IDX_43AD155081C06096 (activity_id), PRIMARY KEY (indicator_form_source_id, activity_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE indicator_form_source_activity ADD CONSTRAINT FK_43AD1550F9FA981E FOREIGN KEY (indicator_form_source_id) REFERENCES indicator_form_source (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE indicator_form_source_activity ADD CONSTRAINT FK_43AD155081C06096 FOREIGN KEY (activity_id) REFERENCES activity (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $this->addSql('ALTER TABLE indicator_form_source_activity DROP FOREIGN KEY FK_43AD1550F9FA981E');
        $this->addSql('ALTER TABLE indicator_form_source_activity DROP FOREIGN KEY FK_43AD155081C06096');
        $this->addSql('DROP TABLE indicator_form_source_activity');
    }
}
