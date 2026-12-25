<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine\Migration;

use App\Doctrine\Migration\ActivitySlotBackfill;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The backfill of Version20261128110000 on a hand-made copy of the tables as they were before the old text columns went: what it links
 * (forms, their documents, any other document of an activity's folder, completions), what it leaves out and counts, and that the
 * statements it plans run.
 */
final class ActivitySlotBackfillTest extends TestCase
{
    private Connection $db;
    /** @var array<string, string> raw id by name */
    private array $id = [];

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE list_item (id BLOB PRIMARY KEY, parent_id BLOB, name TEXT)',
            'CREATE TABLE specific_profile (id BLOB PRIMARY KEY)',
            'CREATE TABLE teacher (id BLOB PRIMARY KEY)',
            'CREATE TABLE activity (id BLOB PRIMARY KEY, folder_id BLOB, list_item_id BLOB, submission_name_full_path INT, split_by_element INT, submission_scope TEXT)',
            'CREATE TABLE activity_slot (id BLOB PRIMARY KEY, activity_id BLOB, cycle_year INT, profile_id BLOB, list_item_id BLOB, element_id BLOB, teacher_id BLOB, slot_key TEXT)',
            'CREATE TABLE activity_slot_value (id BLOB PRIMARY KEY, slot_id BLOB, position INT, list_item_id BLOB)',
            'CREATE TABLE activity_completion (id BLOB PRIMARY KEY, combination TEXT)',
            'CREATE TABLE activity_completion_value (id BLOB PRIMARY KEY, completion_id BLOB, position INT, list_item_id BLOB)',
            'CREATE TABLE form_submission (id BLOB PRIMARY KEY, activity_id BLOB, slot_key TEXT, cycle_year INT, document_id BLOB, activity_slot_id BLOB)',
            'CREATE TABLE document (id BLOB PRIMARY KEY, folder_id BLOB, name TEXT, upload_profile_id BLOB, upload_list_item_id BLOB, slot_combination TEXT, activity_cycle_year INT, activity_slot_id BLOB)',
            'CREATE TABLE document_revision (id BLOB PRIMARY KEY, document_id BLOB, version INT, uploaded_by_id BLOB)',
        ] as $sql) {
            $this->db->executeStatement($sql);
        }
    }

    private function raw(string $name): string
    {
        return $this->id[$name] ??= Uuid::v7()->toBinary();
    }

    private function row(string $table, array $values): void
    {
        // A name of an id already made stands for it.
        $values = array_map(fn (mixed $v): mixed => is_string($v) && isset($this->id[$v]) ? $this->id[$v] : $v, $values);
        // Raw ids go as BLOBs (as the platforms' ids are stored), so that the statements the backfill plans compare like with like.
        $types = array_map(static fn (mixed $v): \Doctrine\DBAL\ParameterType => is_string($v) && strlen($v) === 16 ? \Doctrine\DBAL\ParameterType::BINARY : \Doctrine\DBAL\ParameterType::STRING, $values);
        $this->db->insert($table, $values, array_values($types));
    }

    private function seedBase(): void
    {
        foreach (['profile', 'teacher'] as $name) {
            $this->row($name === 'profile' ? 'specific_profile' : 'teacher', ['id' => $this->raw($name)]);
        }
        // «Evaluación» (root) with two leaves, and two leaves under «Grupos» that share a name.
        $this->row('list_item', ['id' => $this->raw('eval'), 'parent_id' => null, 'name' => 'Evaluación']);
        $this->row('list_item', ['id' => $this->raw('first'), 'parent_id' => 'eval', 'name' => '1ª']);
        $this->row('list_item', ['id' => $this->raw('second'), 'parent_id' => 'eval', 'name' => '2ª']);
        $this->row('list_item', ['id' => $this->raw('groups'), 'parent_id' => null, 'name' => 'Grupos']);
        $this->row('list_item', ['id' => $this->raw('a1'), 'parent_id' => 'groups', 'name' => '1º']);
        $this->row('list_item', ['id' => $this->raw('a2'), 'parent_id' => 'groups', 'name' => '1º']);
        $this->row('list_item', ['id' => $this->raw('only'), 'parent_id' => 'groups', 'name' => '2º']);
        $this->row('activity', ['id' => $this->raw('activity'), 'folder_id' => $this->raw('folder'), 'list_item_id' => null, 'submission_name_full_path' => 0, 'split_by_element' => 0, 'submission_scope' => 'individual']);
    }

    /** @return array{0: int, 1: ActivitySlotBackfill} how many statements ran, and the plan */
    private function backfill(): array
    {
        $plan = ActivitySlotBackfill::plan($this->db);
        foreach ($plan->statements() as $statement) {
            $this->db->executeStatement($statement['sql'], $statement['params'], $statement['types']);
        }

        return [count($plan->statements()), $plan];
    }

    private function slotOf(string $table, string $name): ?string
    {
        $value = $this->db->fetchOne('SELECT activity_slot_id FROM ' . $table . ' WHERE id = ?', [$this->raw($name)], [\Doctrine\DBAL\ParameterType::BINARY]);

        return $value === false || $value === null ? null : (string) $value;
    }

    public function testItIsPlannableOnlyWhereTheSlotTablesAndTheOldColumnsAre(): void
    {
        self::assertTrue(ActivitySlotBackfill::isPlannable($this->db));

        $this->db->executeStatement('DROP TABLE activity_slot_value');
        self::assertFalse(ActivitySlotBackfill::isPlannable($this->db), 'a table missing: the previous migration has not run');
    }

    public function testItIsNotPlannableWhenTheOldSlotKeyIsGone(): void
    {
        $this->db->executeStatement('DROP TABLE form_submission');
        $this->db->executeStatement('CREATE TABLE form_submission (id BLOB PRIMARY KEY, activity_slot_id BLOB)');

        self::assertFalse(ActivitySlotBackfill::isPlannable($this->db));
    }

    public function testAFormAndItsDocumentGetTheSlotItsKeyNames(): void
    {
        $this->seedBase();
        $key = Uuid::fromBinary($this->raw('profile'))->toRfc4122() . ':::';
        $this->row('document', ['id' => $this->raw('doc'), 'folder_id' => $this->raw('folder'), 'name' => 'Acta', 'upload_profile_id' => null, 'slot_combination' => null, 'activity_cycle_year' => 2026, 'activity_slot_id' => null]);
        $this->row('form_submission', ['id' => $this->raw('form'), 'activity_id' => $this->raw('activity'), 'slot_key' => $key, 'cycle_year' => 2026, 'document_id' => $this->raw('doc'), 'activity_slot_id' => null]);
        // Another form of the same slot shares it; one with a key that is not one, and one naming a profile that is gone, are left out.
        $this->row('form_submission', ['id' => $this->raw('same'), 'activity_id' => $this->raw('activity'), 'slot_key' => $key, 'cycle_year' => 2026, 'document_id' => null, 'activity_slot_id' => null]);
        $this->row('form_submission', ['id' => $this->raw('junk'), 'activity_id' => $this->raw('activity'), 'slot_key' => 'a:b', 'cycle_year' => 2026, 'document_id' => null, 'activity_slot_id' => null]);
        $this->row('form_submission', ['id' => $this->raw('gone'), 'activity_id' => $this->raw('activity'), 'slot_key' => Uuid::v7()->toRfc4122() . ':::', 'cycle_year' => 2026, 'document_id' => null, 'activity_slot_id' => null]);

        [, $plan] = $this->backfill();

        self::assertNotNull($this->slotOf('form_submission', 'form'));
        self::assertSame($this->slotOf('form_submission', 'form'), $this->slotOf('form_submission', 'same'), 'one slot for one key');
        self::assertSame($this->slotOf('form_submission', 'form'), $this->slotOf('document', 'doc'), 'the document a form delivered follows its form');
        self::assertNull($this->slotOf('form_submission', 'junk'));
        self::assertNull($this->slotOf('form_submission', 'gone'));
        self::assertSame(2, $plan->skipped['forms']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM activity_slot'));
    }

    public function testAFormWithTheValuesOfACombinationGetsThemInOrder(): void
    {
        $this->seedBase();
        $first  = Uuid::fromBinary($this->raw('first'))->toRfc4122();
        $second = Uuid::fromBinary($this->raw('second'))->toRfc4122();
        $key    = Uuid::fromBinary($this->raw('profile'))->toRfc4122() . ':::' . ':' . $first . '+' . $second;
        $this->row('form_submission', ['id' => $this->raw('form'), 'activity_id' => $this->raw('activity'), 'slot_key' => $key, 'cycle_year' => 2026, 'document_id' => null, 'activity_slot_id' => null]);

        $this->backfill();

        $values = $this->db->fetchFirstColumn('SELECT list_item_id FROM activity_slot_value ORDER BY position');
        self::assertSame([$this->raw('first'), $this->raw('second')], array_map(static fn (mixed $v): string => (string) $v, $values));
    }

    public function testASlotThatAlreadyExistsIsReusedAndNeverDuplicated(): void
    {
        $this->seedBase();
        $profile = Uuid::fromBinary($this->raw('profile'))->toRfc4122();
        $key     = $profile . ':::';
        $this->row('activity_slot', ['id' => $this->raw('slot'), 'activity_id' => $this->raw('activity'), 'cycle_year' => 2026, 'profile_id' => $this->raw('profile'), 'list_item_id' => null, 'element_id' => null, 'teacher_id' => null, 'slot_key' => $key]);
        $this->row('form_submission', ['id' => $this->raw('form'), 'activity_id' => $this->raw('activity'), 'slot_key' => $key, 'cycle_year' => 2026, 'document_id' => null, 'activity_slot_id' => null]);

        $this->backfill();

        self::assertSame($this->raw('slot'), $this->slotOf('form_submission', 'form'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM activity_slot'));
    }

    public function testADocumentOfAnIndividualActivityTakesItsFirstUploader(): void
    {
        $this->seedBase();
        $this->row('document', ['id' => $this->raw('doc'), 'folder_id' => $this->raw('folder'), 'name' => 'Informe', 'upload_profile_id' => $this->raw('profile'), 'upload_list_item_id' => null, 'slot_combination' => '', 'activity_cycle_year' => 2026, 'activity_slot_id' => null]);
        $this->row('document_revision', ['id' => $this->raw('rev2'), 'document_id' => $this->raw('doc'), 'version' => 2, 'uploaded_by_id' => Uuid::v7()->toBinary()]);
        $this->row('document_revision', ['id' => $this->raw('rev1'), 'document_id' => $this->raw('doc'), 'version' => 1, 'uploaded_by_id' => $this->raw('teacher')]);
        // One with no upload profile cannot be placed; one that is not of an activity's folder is not its business.
        $this->row('document', ['id' => $this->raw('noprofile'), 'folder_id' => $this->raw('folder'), 'name' => 'Suelto', 'upload_profile_id' => null, 'slot_combination' => '', 'activity_cycle_year' => 2026, 'activity_slot_id' => null]);
        $this->row('document', ['id' => $this->raw('elsewhere'), 'folder_id' => $this->raw('other'), 'name' => 'Otro', 'upload_profile_id' => $this->raw('profile'), 'slot_combination' => '', 'activity_cycle_year' => 2026, 'activity_slot_id' => null]);

        [, $plan] = $this->backfill();

        $slot = $this->slotOf('document', 'doc');
        self::assertNotNull($slot);
        self::assertSame($this->raw('teacher'), (string) $this->db->fetchOne('SELECT teacher_id FROM activity_slot WHERE id = ?', [$slot], [\Doctrine\DBAL\ParameterType::BINARY]), 'the teacher who uploaded the first version');
        self::assertNull($this->slotOf('document', 'noprofile'));
        self::assertNull($this->slotOf('document', 'elsewhere'));
        self::assertSame(1, $plan->skipped['documents']);
    }

    public function testADocumentOfAnActivitySplitByElementFindsItsElementByTheNameInItsTitle(): void
    {
        $this->seedBase();
        $this->db->executeStatement('UPDATE activity SET list_item_id = ?, split_by_element = 1, submission_scope = ?', [$this->raw('groups'), 'shared'], [\Doctrine\DBAL\ParameterType::BINARY, \Doctrine\DBAL\ParameterType::STRING]);
        foreach (['ok' => '2º', 'shared' => '1º', 'unknown' => 'Inventado'] as $name => $title) {
            $this->row('document', ['id' => $this->raw($name), 'folder_id' => $this->raw('folder'), 'name' => $title, 'upload_profile_id' => $this->raw('profile'), 'upload_list_item_id' => null, 'slot_combination' => '', 'activity_cycle_year' => 2026, 'activity_slot_id' => null]);
        }
        // A combination value after the name: « · 1ª» is left out when reading it.
        $this->row('document', ['id' => $this->raw('withvalue'), 'folder_id' => $this->raw('folder'), 'name' => '2º · 1ª', 'upload_profile_id' => $this->raw('profile'), 'upload_list_item_id' => null, 'slot_combination' => Uuid::fromBinary($this->raw('first'))->toRfc4122(), 'activity_cycle_year' => 2026, 'activity_slot_id' => null]);

        [, $plan] = $this->backfill();

        $slot = $this->slotOf('document', 'ok');
        self::assertNotNull($slot);
        self::assertSame($this->raw('only'), (string) $this->db->fetchOne('SELECT element_id FROM activity_slot WHERE id = ?', [$slot], [\Doctrine\DBAL\ParameterType::BINARY]));
        self::assertNull($this->slotOf('document', 'shared'), 'a name two elements share names neither');
        self::assertNull($this->slotOf('document', 'unknown'));
        self::assertNotNull($this->slotOf('document', 'withvalue'));
        self::assertSame(2, $plan->skipped['documents']);
    }

    public function testTheValuesOfACompletionComeFromItsCombination(): void
    {
        $this->seedBase();
        $first  = Uuid::fromBinary($this->raw('first'))->toRfc4122();
        $second = Uuid::fromBinary($this->raw('second'))->toRfc4122();
        $this->row('activity_completion', ['id' => $this->raw('done'), 'combination' => $first . '+' . $second]);
        $this->row('activity_completion', ['id' => $this->raw('broken'), 'combination' => $first . '+' . Uuid::v7()->toRfc4122()]);
        $this->row('activity_completion', ['id' => $this->raw('plain'), 'combination' => null]);
        $this->row('activity_completion', ['id' => $this->raw('already'), 'combination' => $first]);
        $this->row('activity_completion_value', ['id' => Uuid::v7()->toBinary(), 'completion_id' => $this->raw('already'), 'position' => 0, 'list_item_id' => $this->raw('first')]);

        [, $plan] = $this->backfill();

        $rows = $this->db->fetchAllAssociative('SELECT completion_id, list_item_id FROM activity_completion_value WHERE completion_id = ? ORDER BY position', [$this->raw('done')], [\Doctrine\DBAL\ParameterType::BINARY]);
        self::assertSame([$this->raw('first'), $this->raw('second')], array_map(static fn (array $r): string => (string) $r['list_item_id'], $rows));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM activity_completion_value WHERE completion_id = ?', [$this->raw('already')], [\Doctrine\DBAL\ParameterType::BINARY]), 'one that has its values is left alone');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM activity_completion_value WHERE completion_id = ?', [$this->raw('broken')], [\Doctrine\DBAL\ParameterType::BINARY]));
        self::assertSame(1, $plan->skipped['completions']);
    }
}
