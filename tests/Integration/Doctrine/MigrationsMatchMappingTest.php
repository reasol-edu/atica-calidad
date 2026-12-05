<?php

declare(strict_types=1);

namespace App\Tests\Integration\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\ColumnDiff;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migrations and the entity mapping describe the same schema (brought from GestConv+).
 *
 * The suite creates its tables from the mapping and the installations from the migrations: if they drift apart (a cascade delete
 * or a default that is only in one of them), the tests check a schema nobody has, and a future `migrations:diff` would propose
 * undoing what the migrations did on purpose.
 *
 * It needs a database created with the migrations, in SCHEMA_DRIFT_DATABASE_URL (CI prepares one for PostgreSQL and MySQL);
 * without it, it is skipped. The differences that change nothing are tolerated:
 * - the names of the indexes (the migrations follow their own convention, `idx_…`; Doctrine computes one);
 * - the column comments (`(DC2Type:…)`, which DBAL 4 no longer uses);
 * - a `SERIAL` autoincrement key against `IDENTITY` in PostgreSQL;
 * - the tables that are not in the mapping (Messenger's queue and the migrations' versions) and the sequences.
 *
 * Not with SQLite: its introspection cannot tell a uuid from a text nor a boolean from an integer, and everything would differ.
 */
#[Group('schema-drift')]
final class MigrationsMatchMappingTest extends KernelTestCase
{
    private const array IGNORED_TABLES = ['doctrine_migration_versions', 'messenger_messages'];

    private bool $unsignedMatters = false;

    public function testMigratedSchemaMatchesTheEntityMapping(): void
    {
        $url = getenv('SCHEMA_DRIFT_DATABASE_URL');
        if (!\is_string($url) || $url === '') {
            self::markTestSkipped('No SCHEMA_DRIFT_DATABASE_URL (a database created with the migrations).');
        }

        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        $migrated = $this->connect($url);
        if ($migrated->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite\'s introspection cannot tell the types apart (uuid, boolean, text): nothing to compare.');
        }
        // Only MySQL has unsigned integers; in PostgreSQL the mapping's option never reaches the database.
        $this->unsignedMatters = $migrated->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        self::assertSame(
            $em->getConnection()->getDatabasePlatform()::class,
            $migrated->getDatabasePlatform()::class,
            'SCHEMA_DRIFT_DATABASE_URL must be of the same platform as DATABASE_URL.',
        );

        $from = $this->withoutIgnoredTables($migrated->createSchemaManager()->introspectSchema());
        $to   = $this->withoutIgnoredTables((new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata()));

        $diff = $migrated->createSchemaManager()->createComparator()->compareSchemas($from, $to);

        $problems = [];
        foreach ($diff->getCreatedTables() as $table) {
            $problems[] = \sprintf('table %s: in the mapping, not in the migrations', $table->getName());
        }
        foreach ($diff->getDroppedTables() as $table) {
            $problems[] = \sprintf('table %s: in the migrations, not in the mapping', $table->getName());
        }
        foreach ($diff->getAlteredTables() as $tableDiff) {
            array_push($problems, ...$this->tableProblems($tableDiff));
        }

        $migrated->close();

        self::assertSame([], $problems, "The migrations and the mapping differ:\n- " . implode("\n- ", $problems));
    }

    private function connect(string $url): Connection
    {
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'sqlite' => 'pdo_sqlite']))->parse($url);

        return DriverManager::getConnection($params);
    }

    private function withoutIgnoredTables(Schema $schema): Schema
    {
        foreach (self::IGNORED_TABLES as $name) {
            if ($schema->hasTable($name)) {
                $schema->dropTable($name);
            }
        }

        return $schema;
    }

    /** @return list<string> */
    private function tableProblems(TableDiff $diff): array
    {
        $table    = $diff->getOldTable()->getName();
        $problems = [];

        foreach ($diff->getAddedColumns() as $column) {
            $problems[] = \sprintf('%s.%s: column only in the mapping', $table, $column->getName());
        }
        foreach ($diff->getDroppedColumns() as $column) {
            $problems[] = \sprintf('%s.%s: column only in the migrations', $table, $column->getName());
        }
        foreach ($diff->getChangedColumns() as $columnDiff) {
            $changes = $this->columnChanges($columnDiff);
            if ($changes !== []) {
                $problems[] = \sprintf('%s.%s: %s differs', $table, $columnDiff->getOldColumn()->getName(), implode(', ', $changes));
            }
        }

        // An index that only changes its name shows as «renamed» and does not count; one missing or extra does.
        foreach ($diff->getAddedIndexes() as $index) {
            $problems[] = \sprintf('%s: index (%s) only in the mapping', $table, implode(', ', $index->getColumns()));
        }
        foreach ($diff->getDroppedIndexes() as $index) {
            $problems[] = \sprintf('%s: index %s (%s) only in the migrations', $table, $index->getName(), implode(', ', $index->getColumns()));
        }
        foreach ($diff->getModifiedIndexes() as $index) {
            $problems[] = \sprintf('%s: index %s (%s) is different', $table, $index->getName(), implode(', ', $index->getColumns()));
        }

        // Foreign keys are compared by definition (columns, table, ON DELETE), not by name.
        foreach ($diff->getAddedForeignKeys() as $key) {
            $problems[] = \sprintf('%s: foreign key (%s) → %s %s only in the mapping', $table, implode(', ', $key->getLocalColumns()), $key->getForeignTableName(), $this->onDelete($key->getOptions()));
        }
        foreach ($diff->getDroppedForeignKeys() as $key) {
            $problems[] = \sprintf('%s: foreign key %s (%s) → %s %s only in the migrations', $table, $key->getName(), implode(', ', $key->getLocalColumns()), $key->getForeignTableName(), $this->onDelete($key->getOptions()));
        }

        return $problems;
    }

    /** @return list<string> */
    private function columnChanges(ColumnDiff $diff): array
    {
        $old = $diff->getOldColumn();
        $new = $diff->getNewColumn();

        // PostgreSQL: SERIAL (a sequence as the default) against IDENTITY, both autoincrement.
        $serialVsIdentity = $new->getAutoincrement()
            && \is_string($old->getDefault()) && str_starts_with($old->getDefault(), 'nextval(');

        $changes = [];
        if ($diff->hasTypeChanged()) {
            $changes[] = \sprintf('the type (%s → %s)', $old->getType()::class, $new->getType()::class);
        }
        if ($diff->hasLengthChanged()) {
            $changes[] = \sprintf('the length (%s → %s)', var_export($old->getLength(), true), var_export($new->getLength(), true));
        }
        if ($diff->hasPrecisionChanged() || $diff->hasScaleChanged()) {
            $changes[] = 'the precision';
        }
        if ($diff->hasUnsignedChanged() && $this->unsignedMatters) {
            $changes[] = 'the sign';
        }
        if ($diff->hasFixedChanged()) {
            $changes[] = 'the fixed length';
        }
        if ($diff->hasNotNullChanged()) {
            $changes[] = $new->getNotnull() ? 'nullable in the migrations' : 'nullable in the mapping';
        }
        if ($diff->hasDefaultChanged() && !$serialVsIdentity) {
            $changes[] = \sprintf('the default (%s → %s)', var_export($old->getDefault(), true), var_export($new->getDefault(), true));
        }
        if ($diff->hasAutoIncrementChanged() && !$serialVsIdentity) {
            $changes[] = 'the autoincrement';
        }
        // The ORM adds `version => false` to the columns that are not a version, and MySQL's introspection null `charset`/
        // `collation` to those that are not text: neither changes the column.
        $platformOptions = static fn (array $options): array => array_filter(array_diff_key($options, ['version' => true]), static fn (mixed $value): bool => $value !== null);
        if ($platformOptions($old->getPlatformOptions()) != $platformOptions($new->getPlatformOptions())) {
            $changes[] = \sprintf('the platform options (%s → %s)', json_encode($old->getPlatformOptions()), json_encode($new->getPlatformOptions()));
        }

        return $changes;
    }

    /** @param array<string, mixed> $options */
    private function onDelete(array $options): string
    {
        $onDelete = $options['onDelete'] ?? null;

        return \is_string($onDelete) ? 'ON DELETE ' . $onDelete : '';
    }
}
