<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * El encabezado y el pie predeterminados de los documentos pasan a estar vacíos en la definición del ajuste: lo que se aplica sin valor
 * propio es el de la aplicación, escrito en el idioma de la pantalla (FormLayout). Lo que un centro o la plataforma hayan escrito se queda
 * como está (PostgreSQL). down() devuelve los textos que llevaban antes.
 */
final class Version20261206120000 extends AbstractMigration
{
    private const string HEADER = '<table style="width: 100%; border-collapse: collapse"><tbody><tr><td rowspan="3" data-colwidth="360" style="border: 1px solid #555555; padding: 4px; text-align: center; vertical-align: middle"><p style="text-align: center">{logo}</p></td><td colspan="3" data-colwidth="480,232,272" style="border: 1px solid #555555; padding: 4px; text-align: center; vertical-align: middle; background-color: #eef2ea"><p style="text-align: center"><strong>{centro} - {localidad}</strong></p></td><td rowspan="3" data-colwidth="360" style="border: 1px solid #555555; padding: 4px; text-align: center; vertical-align: middle"><p style="text-align: center">{logo2}</p></td></tr><tr><td colspan="3" style="border: 1px solid #555555; padding: 4px; text-align: center"><p style="text-align: center"><strong>{titulo}</strong></p></td></tr><tr><td style="border: 1px solid #555555; padding: 4px; text-align: center"><p style="text-align: center">{codigo}</p></td><td style="border: 1px solid #555555; padding: 4px; text-align: center"><p style="text-align: center">REV: {revision}</p></td><td style="border: 1px solid #555555; padding: 4px; text-align: center"><p style="text-align: center">Página {pagina} de {paginas}</p></td></tr></tbody></table>';

    private const string FOOTER = '<table style="width: 100%; border-collapse: collapse"><tbody><tr><td style="border: none; padding: 2px"><p>{codigo}</p></td><td style="border: none; padding: 2px; text-align: right"><p style="text-align: right">Fecha: {fecha_revision}</p></td></tr></tbody></table>';

    public function getDescription(): string
    {
        return 'Encabezado y pie predeterminados de los documentos: vacíos, el de la aplicación (PostgreSQL)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql("UPDATE setting_definition SET default_value = '' WHERE key IN ('forms.document_header', 'forms.document_footer')");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql("UPDATE setting_definition SET default_value = ? WHERE key = 'forms.document_header'", [self::HEADER]);
        $this->addSql("UPDATE setting_definition SET default_value = ? WHERE key = 'forms.document_footer'", [self::FOOTER]);
    }
}
