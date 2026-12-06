<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * The real Spanish translations (`translations/*.es.yaml`, one domain per file) in a translator that needs no kernel: for the unit
 * tests of services that build texts with a TranslatorInterface and assert what a person reads.
 */
final class SpanishTranslator
{
    public static function create(): Translator
    {
        $translator = new Translator('es');
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (glob(\dirname(__DIR__, 2) . '/translations/*.es.yaml') ?: [] as $file) {
            // «admin.es.yaml» → the domain «admin».
            $translator->addResource('yaml', $file, 'es', basename($file, '.es.yaml'));
        }

        return $translator;
    }
}
