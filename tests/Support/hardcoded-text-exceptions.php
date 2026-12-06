<?php

declare(strict_types=1);

/**
 * The Spanish text that is allowed to stay written in the code (see HardcodedTextTest). Every entry says WHY: if the text is something
 * a user reads, it does not belong here but in translations/.
 *
 *  - 'paths': whole files that are not translatable text (fixtures, composer-time output, static pages): path prefix => reason.
 *  - 'texts': a piece of text in one file (it is enough that the text of what the scanner finds contains it): [file, text, reason].
 *
 * An entry that no longer matches anything fails the test too: remove it.
 */
return [
    'paths' => [
        'src/Command/LoadDemo'                                     => 'datos de demostración (los carga app:load-demo-data): contenido de ejemplo, no textos de la aplicación',
        'src/Command/LoadVolumeDataCommand.php'                    => 'datos de prueba de volumen: contenido de ejemplo, no textos de la aplicación',
        'src/Command/HomeNoteCommand.php'                          => 'orden de uso interno, fuera de las traducciones a propósito',
        'src/Composer/ProductionAssets.php'                        => 'salida de Composer al instalar: se ejecuta antes de que exista el contenedor, sin traductor',
        'templates/bundles/TwigBundle/Exception/error500.html.twig' => 'página estática a propósito: la del error del servidor no debe depender del traductor, que puede ser lo que falla',
        'templates/bundles/TwigBundle/Exception/error.html.twig'    => 'página estática a propósito (como la del error 500)',
    ],
    'texts' => [
        ['src/Controller/Admin/BackupController.php', 'RESTAURAR', 'palabra que se escribe para confirmar una restauración: es un valor que se compara, igual en todos los idiomas de la interfaz'],
        ['src/Service/NonWorkingDayCsvImporter.php', 'Descripción de la festividad', 'cabecera de la columna del CSV que exporta Séneca: viene así de fuera'],
        ['src/Service/Form/Office/DocxDocument.php', 'w:lang', 'XML del documento: el idioma del texto escrito (es-ES), no un texto'],
        ['src/Service/Form/Office/OdtDocument.php', 'fo:language', 'XML del documento: el idioma del texto escrito (es), no un texto'],
        ['assets/utils/confirm_dialog.js', 'Cancelar', 'texto de último recurso: la página los entrega traducidos en data-confirm-*-value'],
        ['assets/utils/confirm_dialog.js', 'Aceptar', 'texto de último recurso: la página los entrega traducidos en data-confirm-*-value'],
        ['assets/utils/rich_text_editor.js', 'Título (nivel 1)', 'texto de último recurso: la página entrega los traducidos en data-rich-text-labels'],
        ['assets/utils/rich_text_editor.js', 'Título (nivel 2)', 'ídem'],
        ['assets/utils/rich_text_editor.js', 'Negrita', 'ídem'],
        ['assets/utils/rich_text_editor.js', 'Cursiva', 'ídem'],
        ['assets/utils/rich_text_editor.js', 'Subrayado', 'ídem'],
        ['assets/utils/rich_text_editor.js', 'Lista con viñetas', 'ídem'],
        ['assets/utils/rich_text_editor.js', 'Dirección del enlace', 'ídem'],
        ['assets/utils/rich_text_editor.js', 'Aplicar', 'ídem'],
    ],
];
