<?php

declare(strict_types=1);

namespace App\Tests\Integration\Component;

use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Repository\AcademicYearRepository;
use App\Repository\EducationalCentreRepository;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The live components ask who may use them on every request (AuthorizedOnEveryRequest), not only when the page renders them: their
 * props are signed with the application secret, not with the user, so an open page kept working for someone who had lost the right.
 */
final class LiveComponentReauthorizationTest extends ControllerTestCase
{
    use InteractsWithLiveComponents;

    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    /** A quality manager replaced with the catalogue still open can no longer change it. */
    public function testTheCatalogueStopsWorkingForAQualityManagerReplaced(): void
    {
        $centre  = $this->centre();
        $manager = $this->teacher('calidad');
        $centre->getQualityManagers()->add($manager);
        $this->persist($centre, $manager);
        $this->loginAs($manager, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);

        $centre->getQualityManagers()->removeElement($manager);
        $this->em->flush();

        $this->client->catchExceptions(false);
        $this->expectException(AccessDeniedException::class);
        $component->call('toggleBulkSelectMode');
    }

    /**
     * A teacher taken off a centre stops reaching its «Mis actividades» (even by just re-rendering it) while still working in another
     * one: the session holds the other centre, which is valid, so only the component itself can tell that its own centre is not hers.
     */
    public function testMyActivitiesStopsWorkingForATeacherWhoLeftItsCentre(): void
    {
        $centre  = $this->centre();
        $other   = (new EducationalCentre())->setCode('87654321')->setName('Otro')->setCity('Otra ciudad');
        $teacher = $this->teacher('docente');
        $this->persist($centre, $other, $teacher);
        $this->loginAs($teacher, $centre);
        $this->loginAs($teacher, $other);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $component->render();

        /** @var AcademicYearRepository $years */
        $years = self::getContainer()->get(AcademicYearRepository::class);
        foreach ($years->findByCentreOrderedByName($centre) as $year) {
            foreach ($year->getTeachers()->toArray() as $member) {
                $year->getTeachers()->removeElement($member);
            }
        }
        $this->em->flush();
        /** @var EducationalCentreRepository $centres */
        $centres = self::getContainer()->get(EducationalCentreRepository::class);
        self::assertFalse($centres->isAccessibleByTeacher($centre, $teacher), 'the teacher has left the centre');

        $this->client->catchExceptions(false);
        $this->expectException(AccessDeniedException::class);
        $component->set('searchQuery', 'informe');
    }
}
