<?php

declare(strict_types=1);

namespace App\Service\Integrity;

use App\Doctrine\TrashFilter;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\RevisionSeal;
use App\Repository\IdSet;
use App\Service\AppSettingsInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The integrity chain of a centre's documents (RevisionSeal), OPTIONAL: only where the setting «integrity.chain» is on (global, or
 * per centre). Every revision put in force is sealed — RevisionSealListener notices it on any path (approval, an upload to a folder
 * without review, a delivered form, choosing the active revision), and sealMissing() catches up with what is in force and has no
 * seal (when the setting is turned on, and every night) —; verify() recomputes the chain and checks every sealed revision and file
 * against what the database holds now.
 *
 * What is sealed (payload()) is what cannot legitimately change once in force: the revision and its document, its version, its
 * file's SHA-256 and size, who uploaded and who approved it and when, and when it was put in force; the document's name too, for
 * reading, never compared (a document may be renamed).
 */
final class RevisionIntegrity
{
    public const string SETTING = 'integrity.chain';

    /** The «previous hash» of a centre's first link. */
    public const string GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    private const int ATTEMPTS = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AppSettingsInterface $settings,
        private readonly ClockInterface $clock,
    ) {}

    public function isEnabled(EducationalCentre $centre): bool
    {
        return $this->settings->getForCentre(self::SETTING, $centre) === true;
    }

    /**
     * Seals these revisions as put in force now, in this order (they are the centre's: the caller knows). Written at once, each in
     * a savepoint of its own: never part of what the caller flushes, so a seal that fails can never undo an approval.
     *
     * @param list<string> $revisionIds RFC4122
     *
     * @return int how many were sealed
     */
    public function seal(EducationalCentre $centre, array $revisionIds): int
    {
        $sealed = 0;
        foreach ($this->revisionRows($revisionIds) as $row) {
            $this->append($centre, $row);
            ++$sealed;
        }

        return $sealed;
    }

    /** Seals every revision of the centre in force (not in the trash) that has never been sealed. @return int how many */
    public function sealMissing(EducationalCentre $centre): int
    {
        /** @var list<mixed> $ids */
        $ids = $this->em->createQueryBuilder()
            ->select('IDENTITY(d.activeRevision)')
            ->from(Document::class, 'd')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('s.educationalCentre = :centre')
            ->andWhere('d.activeRevision IS NOT NULL')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . RevisionSeal::class . ' x WHERE x.centre = :centre AND x.revisionId = IDENTITY(d.activeRevision))')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getSingleColumnResult();

        return $this->seal($centre, array_keys(IdSet::of($ids)));
    }

    /**
     * The chain checked end to end: each link follows the previous one (no number missing, its «previous hash» is the previous
     * link's) and its hash is that of what it says (nothing edited); each sealed revision still exists — deleted after sealing is
     * told apart — with the version and the file it was sealed with; and each sealed file still has that content (its SHA-256 is
     * computed again, one file at a time). $checkFiles false skips reading the files (the quick check).
     */
    public function verify(EducationalCentre $centre, bool $checkFiles = true): IntegrityReport
    {
        $report     = new IntegrityReport();
        $connection = $this->em->getConnection();
        $expected   = 1;
        $previous   = self::GENESIS;
        /** @var array<string, array{sequence: int, version: int, file: string}> $sealedRevisions the last seal of each revision */
        $sealedRevisions = [];

        $rows = $connection->iterateAssociative(
            'SELECT sequence, revision_id, payload, prev_hash, hash FROM revision_seal WHERE centre_id = ? ORDER BY sequence',
            [$centre->getId()],
            ['uuid'],
        );
        foreach ($rows as $row) {
            $sequence = self::int($row['sequence']);
            $payload  = self::str($row['payload']);
            $hash     = self::str($row['hash']);
            ++$report->links;
            if ($sequence !== $expected) {
                for ($missing = $expected; $missing < $sequence; ++$missing) {
                    $report->missing[] = $missing;
                }
            }
            if (self::str($row['prev_hash']) !== $previous) {
                $report->broken[] = $sequence;
            }
            if (!hash_equals($hash, self::hashOf(self::str($row['prev_hash']), $payload))) {
                $report->edited[] = $sequence;
            }
            $data = json_decode($payload, true);
            if (is_array($data)) {
                $sealedRevisions[self::str($data['revision'] ?? '')] = ['sequence' => $sequence, 'version' => self::int($data['version'] ?? -1), 'file' => self::str($data['file_sha256'] ?? '')];
            }
            $report->head     = $hash;
            $report->headedAt = $sequence;
            $expected = $sequence + 1;
            $previous = $hash;
        }

        $current = $this->currentRevisions($centre);
        $files   = [];
        foreach ($sealedRevisions as $revisionId => $sealed) {
            $now = $current[$revisionId] ?? null;
            if ($now === null) {
                $report->deleted[] = $sealed['sequence'];

                continue;
            }
            if ($now['version'] !== $sealed['version'] || $now['file'] !== $sealed['file']) {
                $report->changed[] = $sealed['sequence'];
            }
            $files[$sealed['file']][] = $sealed['sequence'];
        }

        if ($checkFiles) {
            foreach ($files as $sha256 => $sequences) {
                $content = $this->em->createQueryBuilder()
                    ->select('f.content')->from(DocumentFile::class, 'f')->where('f.hash = :hash')
                    ->setParameter('hash', $sha256)->setMaxResults(1)
                    ->getQuery()->getOneOrNullResult(\Doctrine\ORM\AbstractQuery::HYDRATE_SCALAR_COLUMN);
                if (is_resource($content)) {
                    $content = stream_get_contents($content);
                }
                if (!is_string($content) || !hash_equals($sha256, hash('sha256', $content))) {
                    array_push($report->files, ...$sequences);
                }
                unset($content);
                ++$report->filesChecked;
            }
        }
        sort($report->files);
        sort($report->changed);
        sort($report->deleted);

        return $report;
    }

    /**
     * The sealed data of a revision as canonical JSON (keys in order, no escaping that could vary): the exact bytes hashed.
     *
     * @param array{revision: string, document: string, document_name: string, version: int, file_sha256: string, file_size: int, uploaded_by: string, uploaded_at: string, approved_by: ?string, approved_at: ?string} $revision
     */
    public static function payload(string $centreId, array $revision, \DateTimeImmutable $inForceAt): string
    {
        $data = $revision + ['centre' => $centreId, 'in_force_at' => $inForceAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
        ksort($data);

        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function hashOf(string $previousHash, string $payload): string
    {
        return hash('sha256', $previousHash . "\n" . $payload);
    }

    /**
     * Appends the link of a revision to the centre's chain: the next number after the last link, chained to it. Two requests sealing
     * at once both read the same last link; the unique (centre, number) lets one in, and the other reads again and retries.
     *
     * @param array{revision: string, document: string, document_name: string, version: int, file_sha256: string, file_size: int, uploaded_by: string, uploaded_at: string, approved_by: ?string, approved_at: ?string} $revision
     */
    private function append(EducationalCentre $centre, array $revision): void
    {
        $connection = $this->em->getConnection();
        $centreId   = $centre->getId();
        $payload    = self::payload($centreId->toRfc4122(), $revision, $this->clock->now());
        $last       = $connection->getDatabasePlatform()->modifyLimitQuery('SELECT sequence, hash FROM revision_seal WHERE centre_id = ? ORDER BY sequence DESC', 1);

        for ($attempt = 1; ; ++$attempt) {
            try {
                $connection->transactional(function () use ($connection, $centreId, $revision, $payload, $last): void {
                    $previous = $connection->fetchAssociative($last, [$centreId], ['uuid']);
                    $sequence = $previous === false ? 1 : self::int($previous['sequence']) + 1;
                    $prevHash = $previous === false ? self::GENESIS : self::str($previous['hash']);
                    $connection->insert('revision_seal', [
                        'id'          => Uuid::v7(),
                        'centre_id'   => $centreId,
                        'sequence'    => $sequence,
                        'document_id' => Uuid::fromString($revision['document']),
                        'revision_id' => Uuid::fromString($revision['revision']),
                        'payload'     => $payload,
                        'prev_hash'   => $prevHash,
                        'hash'        => self::hashOf($prevHash, $payload),
                        'sealed_at'   => $this->clock->now(),
                    ], ['uuid', 'uuid', ParameterType::INTEGER, 'uuid', 'uuid', ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, 'datetime_immutable']);
                });

                return;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * What is sealed of each revision, read as scalars (no file is loaded), in the order asked.
     *
     * @param list<string> $revisionIds
     *
     * @return list<array{revision: string, document: string, document_name: string, version: int, file_sha256: string, file_size: int, uploaded_by: string, uploaded_at: string, approved_by: ?string, approved_at: ?string}>
     */
    private function revisionRows(array $revisionIds): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('d.id AS document', 'd.name AS documentName', 'r.version AS version', 'f.hash AS sha256', 'f.size AS size')
            ->addSelect('u.name.firstName AS uploaderFirst', 'u.name.lastName AS uploaderLast', 'r.revisedAt AS uploadedAt')
            ->addSelect('a.name.firstName AS approverFirst', 'a.name.lastName AS approverLast', 'r.approvedAt AS approvedAt')
            ->from(DocumentRevision::class, 'r')
            ->join('r.document', 'd')
            ->join('r.file', 'f')
            ->join('r.uploadedBy', 'u')
            ->leftJoin('r.reviewedBy', 'a')
            ->where('r.id = :id')
            ->getQuery();
        $byId = [];
        // One query per revision, with the id's own type: a seal is one or two revisions; catching up, a few thousand small ones.
        foreach ($revisionIds as $id) {
            /** @var list<array<string, mixed>> $rows */
            $rows = $query->setParameter('id', Uuid::fromString($id), 'uuid')->getScalarResult();
            foreach ($rows as $row) {
                $byId[$id] = [
                    'revision'      => $id,
                    'document'      => (string) array_key_first(IdSet::of([$row['document']])),
                    'document_name' => self::str($row['documentName']),
                    'version'       => self::int($row['version']),
                    'file_sha256'   => self::str($row['sha256']),
                    'file_size'     => self::int($row['size']),
                    'uploaded_by'   => trim(self::str($row['uploaderLast']) . ', ' . self::str($row['uploaderFirst']), ', '),
                    'uploaded_at'   => self::utc($row['uploadedAt']) ?? '',
                    'approved_by'   => $row['approverLast'] === null ? null : trim(self::str($row['approverLast']) . ', ' . self::str($row['approverFirst']), ', '),
                    'approved_at'   => self::utc($row['approvedAt']),
                ];
            }
        }

        return array_values(array_filter(array_map(static fn (string $id): ?array => $byId[$id] ?? null, $revisionIds)));
    }

    /**
     * Every revision of the centre's documents now — in the trash too: a document in the trash has not been altered — with its
     * version and its file's SHA-256.
     *
     * @return array<string, array{version: int, file: string}>
     */
    private function currentRevisions(EducationalCentre $centre): array
    {
        $filters = $this->em->getFilters();
        $enabled = $filters->isEnabled(TrashFilter::NAME);
        if ($enabled) {
            $filters->disable(TrashFilter::NAME);
        }
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = $this->em->createQueryBuilder()
                ->select('r.id AS revision', 'r.version AS version', 'f.hash AS sha256')
                ->from(DocumentRevision::class, 'r')
                ->join('r.document', 'd')
                ->join('d.folder', 'fo')
                ->join('fo.documentSection', 's')
                ->join('r.file', 'f')
                ->where('s.educationalCentre = :centre')
                ->setParameter('centre', $centre->getId(), 'uuid')
                ->getQuery()
                ->getScalarResult();
        } finally {
            if ($enabled) {
                $filters->enable(TrashFilter::NAME);
            }
        }
        $current = [];
        foreach ($rows as $row) {
            $current[(string) array_key_first(IdSet::of([$row['revision']]))] = ['version' => self::int($row['version']), 'file' => self::str($row['sha256'])];
        }

        return $current;
    }

    private static function utc(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }

        return is_string($value) && $value !== '' ? (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z') : null;
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
