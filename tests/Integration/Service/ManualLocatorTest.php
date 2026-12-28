<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Service\ManualLocator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The map of each screen to its chapter of the manual: a heading renamed in docs/manual, or a new screen without help, fails here. */
final class ManualLocatorTest extends KernelTestCase
{
    /** Routes that are not a screen with the application's layout (or that lead to one): nothing to explain in them. */
    private const array NOT_SCREENS = [
        'app_login', 'app_logout', 'app_password_reset', 'app_password_reset_request', 'app_force_password_change',
        'app_search', 'app_entity_autocomplete', 'app_centre_logo', 'app_settings_image_view', 'app_settings_pdf_template_download',
        'app_folder_document_revision_download', 'app_folder_download_zip', 'app_calendar_feed',
        // Empty and hidden from the menu while it has no tools.
        'app_utilities_index',
    ];

    /** @return iterable<string, array{string}> */
    public static function targets(): iterable
    {
        foreach (array_unique([...array_values(ManualLocator::CHAPTERS), 'index']) as $target) {
            yield $target => [$target];
        }
    }

    #[DataProvider('targets')]
    public function testTheChapterAndItsAnchorExist(string $target): void
    {
        [$page, $anchor] = explode('#', $target) + [1 => ''];
        $file = \dirname(__DIR__, 3) . '/docs/manual/' . $page . '.md';

        self::assertFileExists($file);
        if ($anchor !== '') {
            self::assertContains($anchor, self::anchorsOf((string) file_get_contents($file)), \sprintf('%s.md has no heading «#%s».', $page, $anchor));
        }
    }

    public function testEveryEntryOfTheMapIsARouteThatExists(): void
    {
        $routes = array_keys(self::routes());

        foreach (array_keys(ManualLocator::CHAPTERS) as $key) {
            $prefix = explode('?', $key)[0];
            self::assertNotSame([], array_filter($routes, static fn (string $r): bool => str_starts_with($r, $prefix)), \sprintf('No route begins with «%s».', $prefix));
        }
    }

    public function testEveryScreenHasItsChapter(): void
    {
        $without = [];
        foreach (self::routes() as $name => $methods) {
            if (str_starts_with($name, 'app_') && ($methods === [] || \in_array('GET', $methods, true))
                && !\in_array($name, self::NOT_SCREENS, true) && ManualLocator::chapterFor($name) === null) {
                $without[] = $name;
            }
        }

        self::assertSame([], $without, 'Add these screens to ManualLocator::CHAPTERS (or to NOT_SCREENS here if they are not screens).');
    }

    public function testTheMostSpecificEntryWins(): void
    {
        self::assertSame('09-mejora-continua#realizar-la-auditoria', ManualLocator::chapterFor('app_quality_audit_perform'));
        self::assertSame('09-mejora-continua#auditoria-interna', ManualLocator::chapterFor('app_quality_audits'));
        self::assertSame('08-actividades#ver-categorias', ManualLocator::chapterFor('app_activities', 'view'));
        self::assertSame('08-actividades#mis-actividades', ManualLocator::chapterFor('app_activities', 'mine'));
        self::assertNull(ManualLocator::chapterFor('something_else'));
    }

    public function testTheAddressIsConfigurable(): void
    {
        self::assertSame('https://example.org/manual/03-calendario.html', (new ManualLocator('https://example.org/manual/'))->urlFor('app_calendar'));
        self::assertSame('/manual/03-calendario.html#eventos', (new ManualLocator('/manual'))->urlFor('app_calendar', 'events'));
        self::assertSame('/manual/index.html', (new ManualLocator('/manual'))->urlFor('something_else'));
        self::assertNull((new ManualLocator(''))->urlFor('app_calendar'), 'Without a manual there is no link.');
    }

    /** By default, the website that mkdocs.yml says each release is published at. */
    public function testTheDefaultAddressIsThePublishedOne(): void
    {
        self::bootKernel();
        $config = (string) file_get_contents(\dirname(__DIR__, 3) . '/docs/manual/mkdocs.yml');

        self::assertSame(1, preg_match('/^site_url: (\S+)$/m', $config, $m));
        self::assertStringContainsString('use_directory_urls: false', $config, 'The links end in .html.');
        self::assertSame($m[1] . '03-calendario.html', self::getContainer()->get(ManualLocator::class)->urlFor('app_calendar'));
    }

    /** The PDF joins every chapter in one document: an explicit {#id} written in two of them makes pandoc complain of a duplicate. */
    public function testNoTwoChaptersWriteTheSameId(): void
    {
        $files = [];
        foreach (glob(\dirname(__DIR__, 3) . '/docs/manual/*.md') ?: [] as $file) {
            preg_match_all('/^#{1,6} .*\{#([\w-]+)[^}]*\}\s*$/m', (string) file_get_contents($file), $m);
            foreach ($m[1] as $id) {
                $files[$id][] = basename($file);
            }
        }

        self::assertNotSame([], $files);
        self::assertSame([], array_filter($files, static fn (array $in): bool => \count($in) > 1), 'Leave out the {#id} where it is the text of the heading.');
    }

    /** A capture taken before the page was drawn is a rectangle of one color, which weighs next to nothing for its size. */
    public function testNoPictureOfTheManualIsBlank(): void
    {
        $blank = [];
        foreach (glob(\dirname(__DIR__, 3) . '/docs/manual/img/*.png') ?: [] as $file) {
            [$width, $height] = getimagesize($file) ?: [0, 0];
            if (filesize($file) < $width * $height / 200) {
                $blank[] = basename($file);
            }
        }

        self::assertSame([], $blank);
    }

    /** @return array<string, list<string>> name => methods */
    private static function routes(): array
    {
        self::bootKernel();
        $routes = [];
        foreach (self::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            $routes[$name] = array_values($route->getMethods());
        }

        return $routes;
    }

    /**
     * The ids MkDocs gives to the headings: the explicit {#id}, or the text without accents, in lower case and with hyphens.
     *
     * @return list<string>
     */
    private static function anchorsOf(string $markdown): array
    {
        preg_match_all('/^#{1,6} (.+)$/m', $markdown, $m);

        return array_map(static function (string $heading): string {
            if (preg_match('/\{#([\w-]+)\}\s*$/', $heading, $id) === 1) {
                return $id[1];
            }
            $ascii = (string) preg_replace('/[^\x00-\x7F]/', '', (string) \Normalizer::normalize($heading, \Normalizer::FORM_KD));

            return (string) preg_replace('/[-\s]+/', '-', strtolower(trim((string) preg_replace('/[^\w\s-]/', '', $ascii))));
        }, $m[1]);
    }
}
