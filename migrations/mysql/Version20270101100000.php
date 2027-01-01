<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\SubstitutionChainConverter;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Uid\Uuid;

/**
 * Substitutions become one stack per post instead of a chain (MySQL/MariaDB): the chained ones are converted, what a substitute had lost goes
 * back to `inherited` (which is now what was given, not what is left; column `lost` disappears) and the new column `own` keeps what they
 * already had when they started (null in the existing ones: it is not known).
 */
final class Version20270101100000 extends AbstractMigration
{
    private const string COLUMNS = 'id, academic_year_id, replaced_id, substitute_id, starts_on, ended_on, inherited, created_by_id, created_at, ended_by_id';

    public function getDescription(): string
    {
        return 'Sustituciones: una pila por plaza en vez de una cadena (convierte las encadenadas, quita teacher_substitution.lost y añade own) (MySQL/MariaDB)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        $original = $rows = [];
        foreach ($this->connection->fetchAllAssociative('SELECT ' . self::COLUMNS . ', lost FROM teacher_substitution ORDER BY id') as $row) {
            $inherited          = self::decode($row['inherited']);
            $row['inherited']   = array_values(array_unique([...$inherited, ...array_keys(self::decode($row['lost']))]));
            unset($row['lost']);
            $original[$row['id']] = $inherited;
            $rows[$row['id']]     = $row;
        }
        $changes = SubstitutionChainConverter::convert(array_values($rows), static fn (): string => Uuid::v7()->toBinary());

        $final = array_diff_key(array_column($changes['update'], null, 'id') + $rows, array_flip($changes['delete']));
        // The new rows first: where a failure cannot be undone (MySQL), nothing that had been inherited is lost.
        foreach ($changes['insert'] as $row) {
            $this->addSql('INSERT INTO teacher_substitution (' . self::COLUMNS . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $row['id'], $row['academic_year_id'], $row['replaced_id'], $row['substitute_id'], $row['starts_on'], $row['ended_on'],
                json_encode($row['inherited'], \JSON_THROW_ON_ERROR), $row['created_by_id'], $row['created_at'], $row['ended_by_id'],
            ]);
        }
        foreach ($final as $id => $row) {
            if ($row['inherited'] !== $original[$id]) {
                $this->addSql('UPDATE teacher_substitution SET inherited = ? WHERE id = ?', [json_encode($row['inherited'], \JSON_THROW_ON_ERROR), $row['id']]);
            }
        }
        foreach ($changes['delete'] as $id) {
            $this->addSql('DELETE FROM teacher_substitution WHERE id = ?', [$id]);
        }

        $this->addSql('ALTER TABLE teacher_substitution DROP COLUMN lost');
        $this->addSql('ALTER TABLE teacher_substitution ADD COLUMN own JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Esta migración sólo puede ejecutarse en MySQL/MariaDB.');

        // The chains are not put back together: every substitute is left replacing the holder of the post.
        $this->addSql('ALTER TABLE teacher_substitution DROP COLUMN own');
        $this->addSql('ALTER TABLE teacher_substitution ADD COLUMN lost JSON DEFAULT NULL');
    }

    /** @return array<array-key, string> */
    private static function decode(mixed $json): array
    {
        $value = \is_string($json) ? json_decode($json, true, flags: \JSON_THROW_ON_ERROR) : null;

        return \is_array($value) ? array_filter($value, \is_string(...)) : [];
    }
}
