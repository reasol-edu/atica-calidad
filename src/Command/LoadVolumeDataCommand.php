<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivitySubmissionScope;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use App\Service\ActivitySlots;
use App\Service\ActivitySubmissionSlotBuilder;
use App\Service\DocumentCreationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Adds to the demo centre (app:load-demo-data) the volume of a large real one, to see and time the screens under it — never for a
 * real database: a centre of ~150 teachers, 12 departments with 10 subjects each, an activity «Programaciones (volumen)» of one
 * delivery per subject and evaluation (360) with most of them delivered, and a document tree of thousands of documents in folders of
 * a hundred. Everything it creates says «(volumen)» or starts with «vol.», so it is easy to tell apart. Teachers' password: prueba.
 */
#[AsCommand(name: 'app:load-volume-data', description: 'Añade al centro de demostración el volumen de un centro grande (solo para medir; nunca en producción)')]
final class LoadVolumeDataCommand extends Command
{
    private const string CENTRE_CODE = '29700456';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EducationalCentreRepository $centres,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly ActivitySubmissionSlotBuilder $slotBuilder,
        private readonly ActivitySlots $activitySlots,
        private readonly DocumentCreationService $documentCreation,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('teachers', null, InputOption::VALUE_REQUIRED, 'Docentes que se añaden', '150')
            ->addOption('departments', null, InputOption::VALUE_REQUIRED, 'Departamentos', '12')
            ->addOption('subjects', null, InputOption::VALUE_REQUIRED, 'Materias por departamento', '10')
            ->addOption('documents', null, InputOption::VALUE_REQUIRED, 'Documentos del árbol documental', '3000')
            ->addOption('delivered', null, InputOption::VALUE_REQUIRED, 'Porcentaje de entregas hechas', '70');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $centre = $this->centres->findByCode(self::CENTRE_CODE);
        if ($centre === null) {
            $io->error('Antes, php bin/console app:load-demo-data.');

            return Command::FAILURE;
        }
        $teachers    = max(1, self::int($input->getOption('teachers')));
        $departments = max(1, self::int($input->getOption('departments')));
        $subjects    = max(1, self::int($input->getOption('subjects')));
        $documents   = max(0, self::int($input->getOption('documents')));
        $delivered   = min(100, max(0, self::int($input->getOption('delivered'))));

        $start = microtime(true);
        $staff = $this->teachers($centre, $teachers);
        [$profile, $subjectRoot, $evaluation, $heads] = $this->catalogue($centre, $staff, $departments, $subjects);
        $io->text(\sprintf('%d docentes, %d departamentos y %d materias.', $teachers, $departments, $departments * $subjects));

        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Volumen');
        $this->em->persist($section);
        $activity = $this->activity($centre, $section, $profile, $subjectRoot, $evaluation);
        $this->em->flush();
        $count = $this->deliver($activity, $heads, $delivered);
        $io->text(\sprintf('Actividad «Programaciones (volumen)»: %d entregas hechas.', $count));

        $this->tree($section, $staff, $documents);
        $io->text(\sprintf('Árbol documental «Volumen»: %d documentos en carpetas de 100.', $documents));
        $io->success(\sprintf('Volumen cargado en %.1f s.', microtime(true) - $start));

        return Command::SUCCESS;
    }

    /** @return list<Teacher> */
    private function teachers(EducationalCentre $centre, int $count): array
    {
        $year  = $centre->requireActiveAcademicYear();
        $hash  = null;
        $staff = [];
        for ($i = 1; $i <= $count; ++$i) {
            $teacher = (new Teacher(new PersonName('Docente ' . $i, 'Volumen')))->setUsername(\sprintf('vol.%03d', $i));
            // One hash for all (the salt is inside it): hashing 150 times would take most of the run.
            $hash ??= $this->hasher->hashPassword($teacher, 'prueba');
            $teacher->setPassword($hash);
            $teacher->setForcePasswordChange(false);
            $year->addTeacher($teacher);
            $this->em->persist($teacher);
            $staff[] = $teacher;
        }

        return $staff;
    }

    /**
     * A list of departments (the profile «Jefatura de departamento (volumen)» takes its subprofiles from it), one of subjects grouped
     * by department (each associated with its department, and with two teachers), and one of three evaluations.
     *
     * @param list<Teacher> $staff
     *
     * @return array{SpecificProfile, ListItem, ListItem, list<Teacher>}
     */
    private function catalogue(EducationalCentre $centre, array $staff, int $departments, int $subjects): array
    {
        $departmentRoot = $this->item($centre, 'Departamento (volumen)', null, 0);
        $subjectRoot    = $this->item($centre, 'Materia (volumen)', null, 0);
        $evaluation     = $this->item($centre, 'Evaluación (volumen)', null, 0);
        foreach (['1ª', '2ª', '3ª'] as $position => $name) {
            $this->item($centre, $name, $evaluation, $position);
        }
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura de departamento (volumen)')->setListItem($departmentRoot);
        $this->em->persist($profile);

        $heads = [];
        $next  = 0;
        for ($d = 1; $d <= $departments; ++$d) {
            $department = $this->item($centre, 'Departamento ' . $d, $departmentRoot, $d);
            $branch     = $this->item($centre, 'Área ' . $d, $subjectRoot, $d);
            $head       = $staff[($d - 1) % count($staff)];
            $heads[]    = $head;
            $this->em->persist(new SpecificProfileAssignment($profile, $department, $head));
            for ($s = 1; $s <= $subjects; ++$s) {
                $subject = $this->item($centre, \sprintf('Materia %d.%d', $d, $s), $branch, $s);
                $subject->setAssociation($profile, $department);
                $subject->addTeacher($staff[$next++ % count($staff)]);
                $subject->addTeacher($staff[$next++ % count($staff)]);
            }
        }

        return [$profile, $subjectRoot, $evaluation, $heads];
    }

    private function item(EducationalCentre $centre, string $name, ?ListItem $parent, int $position): ListItem
    {
        $item = (new ListItem())->setEducationalCentre($centre)->setName($name)->setParent($parent)->setPosition($position);
        $this->em->persist($item);

        return $item;
    }

    private function activity(EducationalCentre $centre, DocumentSection $section, SpecificProfile $profile, ListItem $subjects, ListItem $evaluation): Activity
    {
        $folder   = (new Folder())->setDocumentSection($section)->setName('Programaciones (volumen)');
        $folder->addUploadProfile($profile);
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Volumen');
        // All year long, so whatever day it is run every delivery can be made and is in the current occurrence.
        $activity = (new Activity())->setCategory($category)->setTitle('Programaciones (volumen)')->setStart(15, 9)->setEnd(14, 9)
            ->setFolder($folder)->setListItem($subjects)->setRequired(true)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $activity->setDimensions([$evaluation], 0);
        foreach ([$folder, $category, $activity] as $entity) {
            $this->em->persist($entity);
        }

        return $activity;
    }

    /** @param list<Teacher> $heads who uploads: the head of the department each delivery is owed by (any of them, for the timing) */
    private function deliver(Activity $activity, array $heads, int $percent): int
    {
        $folder = $activity->getFolder() ?? throw new \LogicException('The volume activity has a folder.');
        $count  = 0;
        foreach ($this->slotBuilder->buildSlots($activity) as $index => $slot) {
            // Every slot whose position falls in the first $percent of each hundred: spread over departments and evaluations.
            if ($index % 100 >= $percent) {
                continue;
            }
            $file = $this->documentCreation->storeFile('Programación ' . $slot->displayName, 'text/plain', 'programacion.txt');
            $this->documentCreation->createFromStoredFile($folder, $slot->displayName, $slot->profile, $slot->listItem, $file, $heads[$count % count($heads)], null, false,
                $this->activitySlots->findOrCreate($activity, $slot, $this->slotBuilder->cycleKeyFor($activity, $slot)));
            if (++$count % 100 === 0) {
                $this->em->flush();
            }
        }
        $this->em->flush();

        return $count;
    }

    /** @param list<Teacher> $staff */
    private function tree(DocumentSection $section, array $staff, int $documents): void
    {
        $folder = null;
        for ($i = 0; $i < $documents; ++$i) {
            if ($i % 100 === 0) {
                $folder = (new Folder())->setDocumentSection($section)->setName(\sprintf('Carpeta %02d (volumen)', intdiv($i, 100) + 1));
                $this->em->persist($folder);
            }
            \assert($folder instanceof Folder);
            $file = $this->documentCreation->storeFile(\sprintf("Documento %d\nActa de la reunión %d del curso.", $i, $i), 'text/plain', 'acta.txt');
            $this->documentCreation->createFromStoredFile($folder, \sprintf('Acta %04d', $i + 1), null, null, $file, $staff[$i % count($staff)]);
            if (($i + 1) % 200 === 0) {
                $this->em->flush();
            }
        }
        $this->em->flush();
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
