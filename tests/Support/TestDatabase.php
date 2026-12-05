<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Prepares the database of each test (brought from GestConv+).
 *
 * With in-memory SQLite every test has a new database and Doctrine's SchemaTool is enough. With PostgreSQL or MySQL (the suite
 * also runs against them, in CI) the database outlives the test, and creating the whole schema for each one (hundreds of DDL
 * statements, which MySQL commits and writes to disk one by one) made the suite tens of times slower. There the schema is
 * created once and, before each test, the tables are only emptied.
 *
 * Some tests do change the schema: the backup restores rebuild it with the migrations (other foreign key names, the versions
 * table, Messenger's queue). If, when a test starts, the tables are not exactly those the last createSchema() left, they are
 * all dropped and created again, as before.
 */
final class TestDatabase
{
    /** @var array<string, list<string>> the tables the last createSchema() left, per connection */
    private static array $expectedTables = [];

    public static function create(EntityManagerInterface $em): void
    {
        $connection = $em->getConnection();
        if (self::isSqlite($connection)) {
            (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

            return;
        }

        self::closeTransactions($connection);
        $key    = self::key($connection);
        $tables = self::tableNames($connection);

        if (isset(self::$expectedTables[$key]) && $tables === self::$expectedTables[$key]) {
            self::emptyTables($connection, $tables);

            return;
        }

        self::dropTables($connection, $tables);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        self::$expectedTables[$key] = self::tableNames($connection);
    }

    public static function drop(EntityManagerInterface $em): void
    {
        if (self::isSqlite($em->getConnection())) {
            (new SchemaTool($em))->dropSchema($em->getMetadataFactory()->getAllMetadata());
        }
        // In PostgreSQL and MySQL nothing is dropped at the end: the next test's create() empties (or rebuilds) it.
    }

    /** The platform by the name the backups use: 'sqlite', 'postgresql' or 'mysql'. */
    public static function platform(Connection $connection): string
    {
        return match (true) {
            $connection->getDatabasePlatform() instanceof PostgreSQLPlatform    => 'postgresql',
            $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform => 'mysql',
            default                                                             => 'sqlite',
        };
    }

    private static function isSqlite(Connection $connection): bool
    {
        return self::platform($connection) === 'sqlite';
    }

    private static function key(Connection $connection): string
    {
        $params = $connection->getParams();

        return self::platform($connection) . '|' . ($params['host'] ?? '') . '|' . ($params['port'] ?? '') . '|' . ($params['dbname'] ?? '');
    }

    /** A test that fails halfway through a transaction leaves it open (in PostgreSQL, aborted). */
    private static function closeTransactions(Connection $connection): void
    {
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
    }

    /** @return list<string> */
    private static function tableNames(Connection $connection): array
    {
        $names = array_map(static fn (string $name): string => trim($name, '"`'), $connection->createSchemaManager()->listTableNames());
        sort($names);

        return $names;
    }

    /** @param list<string> $tables */
    private static function emptyTables(Connection $connection, array $tables): void
    {
        if ($tables === []) {
            return;
        }

        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // TRUNCATE creates new files for each table: with a test's few rows, DELETE is faster. With session_replication_role
            // = replica the foreign key checks do not fire (it needs a superuser, as in the test containers), so order is moot.
            try {
                $connection->executeStatement('SET session_replication_role = replica');
            } catch (\Doctrine\DBAL\Exception) {
                // No superuser: one statement for them all (CASCADE settles the foreign keys), slower.
                $connection->executeStatement('TRUNCATE ' . implode(', ', array_map($connection->quoteSingleIdentifier(...), $tables)) . ' RESTART IDENTITY CASCADE');

                return;
            }
            try {
                foreach ($tables as $table) {
                    $connection->executeStatement('DELETE FROM ' . $connection->quoteSingleIdentifier($table));
                }
            } finally {
                $connection->executeStatement('SET session_replication_role = DEFAULT');
            }

            return;
        }

        // MySQL: TRUNCATE is DDL (it recreates the table); with a test's few rows, DELETE is much faster.
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $connection->executeStatement('DELETE FROM ' . $connection->quoteSingleIdentifier($table));
            }
        } finally {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** @param list<string> $tables */
    private static function dropTables(Connection $connection, array $tables): void
    {
        $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;

        if (!$postgres) {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        }
        try {
            foreach ($tables as $name) {
                $connection->executeStatement(\sprintf('DROP TABLE IF EXISTS %s%s', $connection->quoteSingleIdentifier($name), $postgres ? ' CASCADE' : ''));
            }
        } finally {
            if (!$postgres) {
                $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
    }
}
