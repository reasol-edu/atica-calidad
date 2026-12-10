<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\Document;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Repository\ActivityRepository;
use App\Repository\DocumentRepository;
use App\Repository\EducationalCentreRepository;
use App\Repository\FolderRepository;
use App\Tests\Integration\RepositoryTestCase;

/**
 * The one way to look up, by an id that came from the browser, an activity, a folder or a document of the centre: one of another
 * centre, or an id that is not even a UUID, is simply not found (never an error).
 */
final class FindByIdAndCentreTest extends RepositoryTestCase
{
    /** @return array{EducationalCentre, Activity, Folder, Document} */
    private function centreWithEverything(string $code): array
    {
        $centre   = (new EducationalCentre())->setCode($code)->setName('Centro ' . $code)->setCity('Ciudad');
        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $folder   = (new Folder())->setDocumentSection($section)->setName('Carpeta');
        $document = new Document($folder, 'Documento');
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        $activity = (new Activity())->setCategory($category)->setTitle('Actividad')->setStart(1, 9)->setEnd(30, 6);
        foreach ([$centre, $section, $folder, $document, $category, $activity] as $entity) {
            $this->em->persist($entity);
        }

        return [$centre, $activity, $folder, $document];
    }

    public function testEachFindsOnlyWhatLivesInTheCentre(): void
    {
        [$mine, $activity, $folder, $document] = $this->centreWithEverything('11111111');
        [$other] = $this->centreWithEverything('22222222');
        $this->em->flush();

        /** @var ActivityRepository $activities */
        $activities = self::getContainer()->get(ActivityRepository::class);
        /** @var FolderRepository $folders */
        $folders = self::getContainer()->get(FolderRepository::class);
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);

        self::assertSame($activity, $activities->findByIdAndCentre($activity->getId()->toRfc4122(), $mine));
        self::assertSame($folder, $folders->findByIdAndCentre($folder->getId()->toRfc4122(), $mine));
        self::assertSame($document, $documents->findByIdAndCentre($document->getId()->toRfc4122(), $mine));

        self::assertNull($activities->findByIdAndCentre($activity->getId()->toRfc4122(), $other));
        self::assertNull($folders->findByIdAndCentre($folder->getId()->toRfc4122(), $other));
        self::assertNull($documents->findByIdAndCentre($document->getId()->toRfc4122(), $other));

        foreach (['', 'no-es-un-uuid'] as $bad) {
            self::assertNull($activities->findByIdAndCentre($bad, $mine));
            self::assertNull($folders->findByIdAndCentre($bad, $mine));
            self::assertNull($documents->findByIdAndCentre($bad, $mine));
        }
    }

    /** Two instances of the same row (after a clear()) are the same centre; another centre is not. */
    public function testIsSameAsComparesTheRowNotTheObject(): void
    {
        [$mine] = $this->centreWithEverything('11111111');
        [$other] = $this->centreWithEverything('22222222');
        $this->em->flush();
        $id = $mine->getId()->toRfc4122();
        $this->em->clear();

        /** @var EducationalCentreRepository $centres */
        $centres = self::getContainer()->get(EducationalCentreRepository::class);
        $again   = $centres->findById($id);
        self::assertNotNull($again);
        self::assertNotSame($mine, $again);
        self::assertTrue($again->isSameAs($mine));
        self::assertFalse($again->isSameAs($other));
    }
}
