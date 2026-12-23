<?php

declare(strict_types=1);

namespace App\Tests\Integration\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * The application's Twig functions and filters are declared with `#[AsTwigFunction]` / `#[AsTwigFilter]` on plain classes (src/Twig/): a name
 * mistyped there would only be noticed when a template calls it, so this lists them all.
 */
final class AttributeExtensionsTest extends KernelTestCase
{
    private const array FUNCTIONS = [
        'active_centre', 'can_switch_centre', 'can_switch_year', 'csp_nonce', 'doc_layout_default', 'doc_layout_sample', 'home_note',
        'is_centre_admin', 'is_viewing_past_year', 'maintenance_active', 'next_review_state', 'past_submission_academic_year',
        'two_factor_available', 'ui_theme', 'upload_limits', 'view_year',
    ];

    private const array FILTERS = ['file_size', 'highlight', 'mask_national_id'];

    public function testEveryFunctionAndFilterIsRegistered(): void
    {
        $twig = $this->twig();

        foreach (self::FUNCTIONS as $name) {
            self::assertNotFalse($twig->getFunction($name), "Twig function «{$name}» is not registered.");
        }
        foreach (self::FILTERS as $name) {
            self::assertNotFalse($twig->getFilter($name), "Twig filter «{$name}» is not registered.");
        }
    }

    /** The filter escapes the text itself and is declared safe for HTML (`isSafe: ['html']`): no `|raw` in the templates. */
    public function testTheHighlightFilterIsHtmlSafe(): void
    {
        $html = $this->twig()->createTemplate("{{ text|highlight('uno') }}")->render(['text' => '<b>Uno</b> y otro']);

        self::assertStringStartsWith('&lt;b&gt;<mark', $html);
        self::assertStringContainsString('>Uno</mark>', $html);
        self::assertStringNotContainsString('&lt;mark', $html);
    }

    public function testTheFiltersRunThroughTheirMethods(): void
    {
        $html = $this->twig()->createTemplate("{{ 1536|file_size }} · {{ '12345678Z'|mask_national_id }}")->render();

        self::assertSame('1,5 KiB · ***4567**', $html);
    }

    private function twig(): Environment
    {
        self::bootKernel();

        return self::getContainer()->get('twig');
    }
}
