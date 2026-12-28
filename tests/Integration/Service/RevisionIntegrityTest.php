<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\RevisionSeal;
use App\Entity\SettingType;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Service\DocumentCreationService;
use App\Service\DocumentRevisionReviewer;
use App\Service\Integrity\RevisionIntegrity;
use App\Tests\Integration\RepositoryTestCase;

/**
 * The optional integrity chain: every revision put in force is sealed — approved, uploaded to a folder without review, chosen as the
 * active one —, chained to the previous seal; and the verification finds every way of altering what was sealed.
 */
final class RevisionIntegrityTest extends RepositoryTestCase
{
    private EducationalCentre $centre;
    private Teacher $teacher;
    private Folder $open;
    private Folder $reviewed;

    private function setUpCentre(bool $chainOn): void
    {
        // Through DBAL with «key» quoted: the ORM writes that column unquoted, which MySQL refuses (a reserved word) — the definitions
        // are seeded by the migrations in production, so only a test that runs on MySQL meets it.
        $connection = $this->em->getConnection();
        $connection->insert('setting_definition', [
            'id' => \Symfony\Component\Uid\Uuid::v7(), $connection->getDatabasePlatform()->quoteSingleIdentifier('key') => RevisionIntegrity::SETTING,
            'type' => SettingType::Boolean->value, 'default_value' => $chainOn ? 'true' : 'false', 'global_scope' => true, 'centre_scope' => true,
            'teacher_scope' => false, 'category' => 'settings.category.documents', 'category_order' => 8, 'position' => 30,
        ], ['uuid', \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::BOOLEAN, \Doctrine\DBAL\ParameterType::BOOLEAN, \Doctrine\DBAL\ParameterType::BOOLEAN, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER]);
        $this->centre  = (new EducationalCentre())->setCode('29000002')->setName('IES Prueba')->setCity('Málaga');
        $this->teacher = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('a.ruiz')->setAdmin(true);
        $section       = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Calidad');
        $this->open    = (new Folder())->setDocumentSection($section)->setName('Actas');
        $profile       = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Calidad');
        $this->reviewed = (new Folder())->setDocumentSection($section)->setName('Procedimientos')->addApprover($profile);
        $this->persist($this->centre, $this->teacher, $section, $this->open, $profile, $this->reviewed);
    }

    private function upload(Folder $folder, string $name, string $content): Document
    {
        /** @var DocumentCreationService $creation */
        $creation = self::getContainer()->get(DocumentCreationService::class);
        $document = $creation->createFromStoredFile($folder, $name, null, null, $creation->storeFile($content, 'text/plain', $name . '.txt'), $this->teacher);
        $this->flush();

        return $document;
    }

    private function integrity(): RevisionIntegrity
    {
        /** @var RevisionIntegrity $integrity */
        $integrity = self::getContainer()->get(RevisionIntegrity::class);

        return $integrity;
    }

    /** @return list<RevisionSeal> */
    private function seals(): array
    {
        return $this->em->getRepository(RevisionSeal::class)->findBy([], ['sequence' => 'ASC']);
    }

    public function testEveryWayOfPuttingARevisionInForceIsSealedAndChained(): void
    {
        $this->setUpCentre(true);

        $minutes = $this->upload($this->open, 'Acta de enero', 'acta v1');
        self::assertCount(1, $this->seals(), 'an upload to a folder without review is in force at once');

        $procedure = $this->upload($this->reviewed, 'Procedimiento', 'procedimiento v1');
        self::assertCount(1, $this->seals(), 'pending review: not in force, not sealed');
        $pending = $procedure->getRevisions()->first();
        self::assertInstanceOf(DocumentRevision::class, $pending);
        self::getContainer()->get(DocumentRevisionReviewer::class)->approve($pending, $this->teacher, null, $this->centre);
        self::assertCount(2, $this->seals(), 'approved');

        /** @var DocumentCreationService $creation */
        $creation = self::getContainer()->get(DocumentCreationService::class);
        $first    = $minutes->getActiveRevision();
        $creation->addRevision($minutes, $creation->storeFile('acta v2', 'text/plain', 'acta.txt'), $this->teacher);
        $this->flush();
        self::assertNotNull($first);
        $minutes->setActiveRevision($first);
        $this->flush();
        self::assertCount(4, $this->seals(), 'the new version, and the old one chosen again by hand');

        $seals = $this->seals();
        self::assertSame(RevisionIntegrity::GENESIS, $seals[0]->getPrevHash());
        foreach ($seals as $i => $seal) {
            self::assertSame($i + 1, $seal->getSequence());
            self::assertSame(RevisionIntegrity::hashOf($seal->getPrevHash(), $seal->getPayload()), $seal->getHash());
            if ($i > 0) {
                self::assertSame($seals[$i - 1]->getHash(), $seal->getPrevHash(), 'chained to the previous one');
            }
        }
        $payload = json_decode($seals[0]->getPayload(), true);
        self::assertIsArray($payload);
        self::assertSame(hash('sha256', 'acta v1'), $payload['file_sha256']);
        self::assertSame('Ruiz, Ana', $payload['uploaded_by']);

        $report = $this->integrity()->verify($this->centre);
        self::assertTrue($report->isIntact());
        self::assertSame(4, $report->links);
        self::assertSame($seals[3]->getHash(), $report->head);
    }

    public function testTheVerificationTellsEachKindOfAlterationApart(): void
    {
        $this->setUpCentre(true);
        $a = $this->upload($this->open, 'A', 'contenido A');
        $this->upload($this->open, 'B', 'contenido B');
        $c = $this->upload($this->open, 'C', 'contenido C');
        $this->upload($this->open, 'D', 'contenido D');
        $connection = $this->em->getConnection();

        // A file's content changed straight in the database (its hash column left alone).
        $connection->executeStatement('UPDATE document_file SET content = ? WHERE hash = ?', ['manipulado', hash('sha256', 'contenido A')]);
        // A sealed link edited.
        $connection->executeStatement('UPDATE revision_seal SET payload = REPLACE(payload, ?, ?) WHERE sequence = 2', ['"B"', '"B2"']);
        // A sealed revision deleted for good.
        $revision = $c->getActiveRevision();
        self::assertNotNull($revision);
        $c->setActiveRevision(null);
        $this->flush();
        $this->em->remove($revision);
        $this->flush();
        // A link removed.
        $connection->executeStatement('DELETE FROM revision_seal WHERE sequence = 4');
        unset($a);

        $report = $this->integrity()->verify($this->centre);
        self::assertFalse($report->isIntact());
        self::assertSame([1], $report->files, 'A: its file no longer has the sealed content');
        self::assertSame([2], $report->edited, 'B: its link was edited');
        self::assertSame([3], $report->deleted, 'C: deleted after sealing');
        self::assertSame([], $report->missing, 'the last link removed leaves no gap: only the head moves back');
        self::assertSame(3, $report->headedAt);

        $connection->executeStatement('DELETE FROM revision_seal WHERE sequence = 2');
        self::assertSame([2], $this->integrity()->verify($this->centre, false)->missing, 'one from the middle does');
    }

    public function testWhatIsHashedIsExactlyTheCanonicalPayloadChainedWithTheLine(): void
    {
        // These bytes are what existing seals were hashed with: changing them would break every chain already stored.
        $payload = RevisionIntegrity::payload('c-1', [
            'version'       => 3,
            'revision'      => 'r-1',
            'document'      => 'd-1',
            'document_name' => 'Acta ñ/1',
            'file_sha256'   => 'ab12',
            'file_size'     => 10,
            'uploaded_by'   => 'Ruiz, Ana',
            'uploaded_at'   => '2026-12-24T09:00:00Z',
            'approved_by'   => null,
            'approved_at'   => null,
        ], new \DateTimeImmutable('2026-12-25 11:00:00', new \DateTimeZone('Europe/Madrid')));

        self::assertSame(
            '{"approved_at":null,"approved_by":null,"centre":"c-1","document":"d-1","document_name":"Acta ñ/1","file_sha256":"ab12","file_size":10,'
            . '"in_force_at":"2026-12-25T10:00:00Z","revision":"r-1","uploaded_at":"2026-12-24T09:00:00Z","uploaded_by":"Ruiz, Ana","version":3}',
            $payload,
        );
        self::assertSame(hash('sha256', "anterior\n" . $payload), RevisionIntegrity::hashOf('anterior', $payload));
        self::assertSame('d53d6b91af7caf8fe3d8021f116270137c0079d579a1e16965da80c2ed138ffb', RevisionIntegrity::hashOf('abc', 'def'), 'SHA-256 of «abc», a line break and «def»');
    }

    public function testTheSealCarriesWhoUploadedAndWhoApprovedAndWhen(): void
    {
        $this->setUpCentre(true);
        $this->upload($this->open, 'Acta', 'acta v1');
        $procedure = $this->upload($this->reviewed, 'Procedimiento', 'procedimiento v1');
        $pending   = $procedure->getRevisions()->first();
        self::assertInstanceOf(DocumentRevision::class, $pending);
        self::getContainer()->get(DocumentRevisionReviewer::class)->approve($pending, $this->teacher, null, $this->centre);

        [$uploaded, $approved] = array_map(static fn (RevisionSeal $seal): array => json_decode($seal->getPayload(), true, 512, JSON_THROW_ON_ERROR), $this->seals());
        self::assertSame('Acta', $uploaded['document_name']);
        self::assertSame('Ruiz, Ana', $uploaded['uploaded_by'], 'last name, first name');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $uploaded['uploaded_at']);
        self::assertNull($uploaded['approved_by'], 'put in force without review: nobody approved it');
        self::assertNull($uploaded['approved_at']);
        self::assertSame('Ruiz, Ana', $approved['approved_by']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $approved['approved_at']);
        self::assertSame(hash('sha256', 'procedimiento v1'), $approved['file_sha256']);
        self::assertSame(strlen('procedimiento v1'), $approved['file_size']);
    }

    public function testTheReportListsSharedFilesInOrderAndCountsEachFileOnce(): void
    {
        $this->setUpCentre(true);
        // Revisions 1 and 3 share a file (the same content), 2 has its own.
        $this->upload($this->open, 'A', 'igual');
        $this->upload($this->open, 'B', 'distinto');
        $this->upload($this->open, 'C', 'igual');
        $this->em->getConnection()->executeStatement('UPDATE document_file SET content = ? WHERE hash IN (?, ?)', ['manipulado', hash('sha256', 'igual'), hash('sha256', 'distinto')]);

        $report = $this->integrity()->verify($this->centre);
        self::assertSame([1, 2, 3], $report->files, 'in sequence order, not in the order the files were grouped');
        self::assertSame(2, $report->filesChecked, 'a shared file is read once');
        self::assertSame(3, $report->links);
    }

    public function testADocumentInTheTrashIsNotReportedAsDeletedAndTheTrashFilterComesBackOn(): void
    {
        $this->setUpCentre(true);
        $document = $this->upload($this->open, 'Acta', 'contenido');
        self::getContainer()->get(\App\Service\TrashService::class)->trashDocument($document, $this->teacher);
        $this->flush();

        $filters = $this->em->getFilters();
        self::assertTrue($filters->isEnabled(\App\Doctrine\TrashFilter::NAME), 'precondition: the filter is on');
        $report = $this->integrity()->verify($this->centre);
        self::assertSame([], $report->deleted, 'a document in the trash has not been altered');
        self::assertTrue($report->isIntact());
        self::assertTrue($filters->isEnabled(\App\Doctrine\TrashFilter::NAME), 'and it is on again afterwards');
    }

    public function testCorrectingTheVersionOfARevisionInForceSealsItAgainInsteadOfBreakingTheChain(): void
    {
        $this->setUpCentre(true);
        $document = $this->upload($this->open, 'Acta', 'contenido');
        $revision = $document->getActiveRevision();
        self::assertNotNull($revision);

        $revision->setVersion(0);
        $this->flush();

        self::assertCount(2, $this->seals(), 'the correction is a new link');
        $last = json_decode($this->seals()[1]->getPayload(), true);
        self::assertIsArray($last);
        self::assertSame(0, $last['version']);
        self::assertTrue($this->integrity()->verify($this->centre)->isIntact(), 'compared with the latest seal of the revision');

        // The same change straight in the database is not sealed: it is a tampering.
        $this->em->getConnection()->executeStatement('UPDATE document_revision SET version = 7');
        self::assertSame([2], $this->integrity()->verify($this->centre, false)->changed);
    }

    private function runTheScheduledJob(): void
    {
        /** @var \App\Repository\EducationalCentreRepository $centres */
        $centres = self::getContainer()->get(\App\Repository\EducationalCentreRepository::class);
        /** @var \App\Service\Integrity\TrustedTimestamper $timestamper */
        $timestamper = self::getContainer()->get(\App\Service\Integrity\TrustedTimestamper::class);

        (new \App\MessageHandler\SealIntegrityChainsHandler($centres, $this->integrity(), $timestamper, new \Psr\Log\NullLogger()))(new \App\Message\SealIntegrityChainsMessage());
    }

    /** The worker's daily job (SealIntegrityChainsHandler) only touches the centres that turned the chain on. */
    public function testTheScheduledJobLeavesACentreWithTheChainOffAlone(): void
    {
        $this->setUpCentre(false);
        $this->upload($this->open, 'A', 'contenido A');

        $this->runTheScheduledJob();

        self::assertSame([], $this->seals());
    }

    public function testTheScheduledJobSealsWhatIsMissingWhereTheChainIsOn(): void
    {
        $this->setUpCentre(true);
        $this->upload($this->open, 'A', 'contenido A');
        self::assertCount(1, $this->seals(), 'sealed when it was put in force');
        $this->em->getConnection()->executeStatement('DELETE FROM revision_seal');   // as if a seal had been lost: what the catch-up is for
        $this->em->clear();
        self::assertSame([], $this->seals());

        $this->runTheScheduledJob();

        self::assertCount(1, $this->seals());
        self::assertTrue($this->integrity()->verify($this->centre)->isIntact());
    }

    public function testOffNothingIsSealedAndCatchingUpSealsWhatIsInForce(): void
    {
        $this->setUpCentre(false);
        $this->upload($this->open, 'A', 'contenido A');
        $this->upload($this->open, 'B', 'contenido B');
        $this->upload($this->reviewed, 'Pendiente', 'sin aprobar');
        self::assertSame([], $this->seals(), 'the chain is off by default');

        self::assertSame(2, $this->integrity()->sealMissing($this->centre), 'only what is in force');
        self::assertSame(0, $this->integrity()->sealMissing($this->centre), 'once');
        self::assertTrue($this->integrity()->verify($this->centre)->isIntact());
    }
}
