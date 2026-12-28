<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Where the user manual explains each screen: the only place that maps a route to its chapter (docs/manual/*.md, published as a website by
 * every stable release). ManualLocatorTest checks that every chapter and anchor exists, and that every screen leads somewhere.
 *
 * The address of the manual is APP_MANUAL_URL: the public website by default, a copy of one's own where the browsers have no Internet
 * access (each release includes it), or empty to offer no help at all rather than a link nobody can open.
 */
final class ManualLocator
{
    /** The introduction: who is who, how to get in and which chapter to read. */
    private const string INDEX = 'index';

    /**
     * Route, or the beginning of several, => chapter[#anchor]. The longest one that matches wins. «route?tab=x» is one tab of a screen.
     */
    public const array CHAPTERS = [
        'app_dashboard'                                 => '08-actividades#panel-principal',

        'app_activities'                                => '08-actividades#mis-actividades',
        'app_activities?tab=view'                       => '08-actividades#ver-categorias',
        'app_activity_tracking'                         => '08-actividades#seguimiento',
        'app_activity_bulk'                             => '08-actividades#edicion-en-bloque',
        'app_review_queue'                              => '08-actividades#cola-de-revision',

        'app_calendar'                                  => '03-calendario',
        'app_calendar?tab=events'                       => '03-calendario#eventos',
        'app_calendar_subscription'                     => '03-calendario#suscripcion-al-calendario',
        'app_events_'                                   => '03-calendario#eventos',

        'app_document_tree'                             => '07-arbol-documental',
        'app_document_tree?tab=edit'                    => '07-arbol-documental#secciones-pestana-editar-arbol',
        'app_document_tree_import'                      => '07-arbol-documental#exportar-e-importar',
        'app_document_tree_write'                       => '07-arbol-documental#redactar-un-documento',
        'app_document_tree_write_checker'               => '07-arbol-documental#revisado-por',
        'app_document_tree_outline'                     => '07-arbol-documental#guiones',
        'app_trash_'                                    => '07-arbol-documental#papelera',

        'app_quality_'                                  => '09-mejora-continua',
        'app_quality_report'                            => '09-mejora-continua#comunicar-una-incidencia',
        'app_quality_findings'                          => '09-mejora-continua#el-listado-de-fichas',
        'app_quality_finding'                           => '09-mejora-continua#el-ciclo-de-una-ficha',
        'app_quality_plan'                              => '09-mejora-continua#plan-de-mejora',
        'app_quality_action'                            => '09-mejora-continua#hacer-una-accion',
        'app_quality_indicator'                         => '09-mejora-continua#indicadores',
        'app_quality_calendar'                          => '09-mejora-continua#calendarios-de-medicion',
        'app_quality_audit'                             => '09-mejora-continua#auditoria-interna',
        'app_quality_audit_prepare'                     => '09-mejora-continua#preparar-la-auditoria',
        'app_quality_audit_perform'                     => '09-mejora-continua#realizar-la-auditoria',
        'app_quality_checklist'                         => '09-mejora-continua#listas-de-comprobacion',
        'app_quality_review'                            => '09-mejora-continua#revision-por-la-direccion',

        'app_reports_'                                  => '04-informes',
        'app_reports_compliance'                        => '04-informes#cumplimiento-de-actividades',
        'app_reports_profile_duties'                    => '04-informes#responsabilidades-por-perfil',
        'app_reports_form_data'                         => '04-informes#datos-de-modelos',

        'app_form_model'                                => '12-modelos-de-documento#crear-y-editar-un-modelo',
        'app_form_fill'                                 => '12-modelos-de-documento#rellenar-un-documento',
        'app_form_'                                     => '12-modelos-de-documento',

        'app_responsibilities_'                         => '06-responsabilidades',
        'app_responsibilities_list'                     => '06-responsabilidades#catalogo-del-centro',
        'app_responsibilities_lists_import_seneca'      => '06-responsabilidades#importar-desde-seneca',
        'app_responsibilities_specific_profiles'        => '06-responsabilidades#perfiles-especificos',
        'app_responsibilities_assignments'              => '06-responsabilidades#asignar-perfiles',

        'app_centre_'                                   => '02-preparar-el-curso-academico',
        'app_centre_index'                              => '05-administrar-el-centro',
        'app_centre_years_'                             => '02-preparar-el-curso-academico#cursos-academicos',
        'app_centre_year_setup'                         => '02-preparar-el-curso-academico#preparar-el-nuevo-curso',
        'app_centre_teachers_'                          => '02-preparar-el-curso-academico#docentes-del-centro',
        'app_centre_teachers_import'                    => '02-preparar-el-curso-academico#importar-el-listado-desde-seneca',
        'app_centre_teachers_replace'                   => '02-preparar-el-curso-academico#sustituir-a-un-docente',
        'app_centre_non_working_days_'                  => '02-preparar-el-curso-academico#dias-no-lectivos',
        'app_centre_settings'                           => '02-preparar-el-curso-academico#ajustes-del-centro',
        'app_centre_email_notification_log_'            => '05-administrar-el-centro#registro-de-avisos-por-correo',
        'app_centre_rejection_reasons'                  => '05-administrar-el-centro#motivos-de-rechazo',
        'app_centre_integrity'                          => '05-administrar-el-centro#integridad-de-los-documentos',
        'app_select_centre'                             => '05-administrar-el-centro#varios-centros-en-un-mismo-servidor',
        'app_select_year'                               => '02-preparar-el-curso-academico#cursos-academicos',

        'app_admin'                                     => '10-administrar-la-plataforma',
        'app_admin_centres_'                            => '10-administrar-la-plataforma#centros-educativos',
        'app_admin_teachers_'                           => '10-administrar-la-plataforma#docentes',
        'app_admin_settings'                            => '10-administrar-la-plataforma#ajustes-disponibles',
        'app_admin_backup'                              => '10-administrar-la-plataforma#copias-desde-el-panel',
        'app_admin_activity_log'                        => '10-administrar-la-plataforma#registro-de-actividad',
        'app_admin_system_status'                       => '10-administrar-la-plataforma#estado-del-sistema',

        'app_profile'                                   => '20-mi-perfil',
        'app_profile_settings'                          => '20-mi-perfil#ajustes',
        'app_profile_two_factor'                        => '20-mi-perfil#verificacion-en-dos-pasos',
    ];

    public function __construct(
        #[Autowire('%app.manual_url%')]
        private readonly string $baseUrl,
    ) {}

    /** The address of the chapter that explains this screen (the introduction, if none does), or null when there is no manual to link to. */
    public function urlFor(string $route, string $tab = ''): ?string
    {
        if (trim($this->baseUrl) === '') {
            return null;
        }

        [$page, $anchor] = explode('#', self::chapterFor($route, $tab) ?? self::INDEX) + [1 => ''];

        return rtrim(trim($this->baseUrl), '/') . '/' . $page . '.html' . ($anchor === '' ? '' : '#' . $anchor);
    }

    /** chapter[#anchor] of a screen, or null when the map has none for it. */
    public static function chapterFor(string $route, string $tab = ''): ?string
    {
        if ($tab !== '' && isset(self::CHAPTERS[$route . '?tab=' . $tab])) {
            return self::CHAPTERS[$route . '?tab=' . $tab];
        }

        $best = '';
        foreach (array_keys(self::CHAPTERS) as $prefix) {
            if (str_starts_with($route, $prefix) && \strlen($prefix) > \strlen($best)) {
                $best = $prefix;
            }
        }

        return $best === '' ? null : self::CHAPTERS[$best];
    }
}
