<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Service\Form\FormDefinition;
use App\Service\Form\FormDeliveredRows;
use App\Service\Form\FormLayout;
use App\Service\Form\FormModelPorter;
use App\Service\Form\FormModelService;
use App\Tests\Integration\RepositoryTestCase;

/**
 * The specification of the JSON format (docs/specs/model-json-format.md) is read by people and by AI agents that generate files from
 * it: its examples are imported here, and the behaviours it promises (the layout travels, defaults, what the cleaning does) are
 * checked, so the document cannot drift from the code.
 */
final class ModelJsonSpecExamplesTest extends RepositoryTestCase
{
    private EducationalCentre $centre;
    private Folder $folder;
    private FormModelPorter $porter;
    private FormModelService $models;

    protected function setUp(): void
    {
        parent::setUp();
        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $section      = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Sección');
        $this->folder = (new Folder())->setDocumentSection($section)->setName('Modelos');
        $this->persist($this->centre, $section, $this->folder);

        $this->porter = self::getContainer()->get(FormModelPorter::class);
        $this->models = self::getContainer()->get(FormModelService::class);
    }

    /** @return list<array{kind: string, json: array<string, mixed>}> */
    private static function examples(): array
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3) . '/docs/specs/model-json-format.md');
        preg_match_all('/<!-- spec-example: (\w+) -->\s*```json\n(.*?)\n```/s', $source, $matches, \PREG_SET_ORDER);

        $out = [];
        foreach ($matches as $match) {
            $out[] = ['kind' => $match[1], 'json' => json_decode($match[2], true, 512, \JSON_THROW_ON_ERROR)];
        }

        return $out;
    }

    public function testTheSpecificationHasItsExamples(): void
    {
        self::assertSame(['valid', 'valid', 'importable', 'layout'], array_column(self::examples(), 'kind'));
    }

    public function testTheCompleteExamplesImportAndTheValidOnesHaveNoProblems(): void
    {
        $examples = self::examples();
        foreach ($examples as ['kind' => $kind, 'json' => $json]) {
            if ($kind !== 'valid') {
                continue;
            }
            $result   = $this->porter->import($json, $this->folder, null, null);
            $model    = $result['model'];
            $problems = $this->models->problems($model->getDraftDefinition(), $this->centre, $model);

            self::assertSame($json['name'], $model->getDocument()->getName());
            self::assertSame($json['code'], $model->getCode());
            self::assertSame([], $problems, $json['name'] . ': ' . json_encode($problems, \JSON_UNESCAPED_UNICODE));
            self::assertSame([], $result['unlinked']);
        }
    }

    public function testATableOfDeliveriesLinksTheModelOfTheSameTitleOrIsReported(): void
    {
        $delivered = array_values(array_filter(self::examples(), static fn (array $e): bool => $e['kind'] === 'importable'))[0]['json'];
        $label     = 'Unidades didácticas del grupo';

        // Without a model of that title in the centre: imported, not linked, reported.
        $alone = $this->porter->import($delivered, $this->folder, null, null);
        self::assertSame([$label], $alone['unsourced']);
        $table = FormDeliveredRows::tables($alone['model']->getDraftDefinition())[0];
        self::assertSame('', $table['sourceModel']);
        self::assertSame('temporalizacion', $table['sourceTable']);
        self::assertSame('same', $table['sourceScope']);

        // With the model of the title (here a draft, no revision in force yet): linked by title; the checks still ask for a revision.
        $source = $this->porter->import(self::examples()[1]['json'], $this->folder, null, null)['model'];
        $linked = $this->porter->import($delivered, $this->folder, 'Revisión 2', null);
        self::assertSame([], $linked['unsourced']);
        self::assertSame($source->getId()->toRfc4122(), FormDeliveredRows::tables($linked['model']->getDraftDefinition())[0]['sourceModel']);
        $codes = array_column($this->models->problems($linked['model']->getDraftDefinition(), $this->centre, $linked['model']), 'code');
        self::assertContains('delivered_model_gone', $codes);
    }

    public function testTheLandscapeAndTheOwnHeaderAndFooterOfTheExampleSurvive(): void
    {
        $layout = null;
        foreach (self::examples() as $example) {
            $layout = $example['kind'] === 'layout' ? $example['json'] : $layout;
        }
        self::assertIsArray($layout);

        $minimal = self::examples()[0]['json'];
        $minimal['definition']['layout'] = $layout;
        $stored = $this->porter->import($minimal, $this->folder, 'Con encabezado', null)['model']->getDraftDefinition()['layout'];

        self::assertSame(FormLayout::LANDSCAPE, $stored['orientation']);
        self::assertSame(90, $stored['fontScale']);
        self::assertSame(['top' => 15, 'right' => 15, 'bottom' => 15, 'left' => 15], $stored['margins']);
        self::assertIsString($stored['header']);
        self::assertStringContainsString('{centro} - {localidad}', $stored['header']);
        self::assertStringContainsString('Página {pagina} de {paginas}', (string) $stored['footer']);
        self::assertStringContainsString('{titulo}', (string) $stored['firstHeader']);
    }

    public function testAModelWithItsOwnHeaderFooterAndOrientationTravelsThroughExportAndImport(): void
    {
        $model = $this->models->create($this->folder, 'Origen', 'MD1');
        $definition = self::examples()[0]['json']['definition'];
        $definition['layout'] = [
            'header'      => '<table style="width: 100%"><tbody><tr><td style="text-align: center"><p>{centro} · {codigo}</p></td></tr></tbody></table>',
            'footer'      => null,
            'firstHeader' => null,
            'orientation' => 'landscape',
            'fontScale'   => 110,
            'margins'     => null,
        ];
        $this->models->saveDraft($model, $definition, $model->getDraftVersion(), null);

        $exported = json_decode((string) json_encode($this->porter->export($model), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('landscape', $exported['definition']['layout']['orientation']);
        self::assertStringContainsString('{centro} · {codigo}', $exported['definition']['layout']['header']);
        self::assertNull($exported['definition']['layout']['footer'], 'the footer stays the default of the centre');

        $copy   = $this->porter->import($exported, $this->folder, 'Importado', null)['model']->getDraftDefinition()['layout'];
        $before = $model->getDraftDefinition()['layout'];
        self::assertSame($before, $copy, 'header, footer, orientation, scale and margins come back as they went');
        self::assertNull($copy['footer']);
        self::assertSame(110, $copy['fontScale']);
    }

    public function testWithoutLayoutTheModelUsesTheDefaultHeaderAndFooterAndPortrait(): void
    {
        $model = $this->models->create($this->folder, 'Sin personalizar', 'MD2');
        $this->models->saveDraft($model, self::examples()[0]['json']['definition'], $model->getDraftVersion(), null);

        $layout = $this->porter->export($model)['definition']['layout'];

        self::assertSame(['header' => null, 'footer' => null, 'firstHeader' => null, 'orientation' => 'portrait', 'fontScale' => 100, 'margins' => null], $layout);
    }

    public function testWhatTheSpecificationSaysTheCleaningDoes(): void
    {
        $key = static fn (int $n): string => sprintf('30000000-0000-4000-8000-%012d', $n);
        $json = [
            'format' => 'atica-modelo', 'name' => 'Limpieza',
            'definition' => [
                'sections' => [[
                    'key' => $key(1), 'title' => 'Sección', 'inventada' => 'x',
                    'blocks' => [
                        ['key' => $key(2), 'type' => 'field', 'fieldType' => 'inventado', 'label' => 'Tipo raro', 'min' => 3],
                        ['key' => $key(3), 'type' => 'field', 'fieldType' => 'calculated', 'label' => 'Calc', 'required' => true, 'formula' => '1'],
                        ['key' => $key(4), 'type' => 'field', 'fieldType' => 'short', 'label' => 'Falso pie', 'foot' => true],
                        ['key' => $key(5), 'type' => 'inventado'],
                    ],
                ]],
                'approval' => [['key' => $key(9), 'name' => 'Paso', 'profile' => $key(8)]],
                'layout'   => ['header' => '<p></p>', 'footer' => '', 'orientation' => 'diagonal', 'fontScale' => 400, 'margins' => ['top' => 10, 'right' => 10]],
            ],
        ];

        $definition = $this->porter->import($json, $this->folder, null, null)['model']->getDraftDefinition();
        $blocks     = $definition['sections'][0]['blocks'];

        self::assertArrayNotHasKey('inventada', $definition['sections'][0], 'unknown properties are dropped');
        self::assertSame(['short', 'calculated'], array_column($blocks, 'fieldType'), 'unknown type → short; a foot block and an unknown block type are dropped');
        self::assertNull($blocks[0]['min'], 'min means nothing for a text field');
        self::assertFalse($blocks[1]['required'], 'a calculated field is never required');
        self::assertSame([], $definition['approval'], 'the approval chain is discarded');
        self::assertNull($definition['layout']['header'], 'an empty paragraph is no header: the default applies');
        self::assertNull($definition['layout']['footer']);
        self::assertSame('portrait', $definition['layout']['orientation']);
        self::assertSame(150, $definition['layout']['fontScale'], 'clamped to 50–150');
        self::assertNull($definition['layout']['margins'], 'incomplete margins are no margins');
        self::assertNotSame([], FormDefinition::allKeys($definition));
    }
}
