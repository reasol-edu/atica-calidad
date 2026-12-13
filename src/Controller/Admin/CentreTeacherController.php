<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\TranslatorTrait;
use App\Controller\PastYearGuardTrait;
use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use App\Repository\TeacherRepository;
use App\Service\CentreTeacherImporter;
use App\Service\PendingImportStore;
use App\Service\TeacherAccountValidator;
use App\Service\TeacherImportRow;
use App\Service\TenantContext;
use App\Service\UploadLimits;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use App\Security\Voter\EducationalCentreVoter;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/centro/{centreId}/docentes-curso')]
class CentreTeacherController extends AbstractController
{
    use PastYearGuardTrait;
    use TranslatorTrait;

    /** The kind of import under which its file waits, between the preview and the confirmation, in PendingImportStore. */
    private const string IMPORT_KIND = 'teachers';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EducationalCentreRepository $centres,
        private readonly TeacherRepository $teachers,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TranslatorInterface $translator,
        private readonly TenantContext $tenantContext,
        private readonly CentreTeacherImporter $importer,
        private readonly UploadLimits $uploadLimits,
        private readonly TeacherAccountValidator $validator,
        private readonly PendingImportStore $pendingImports,
    ) {}

    #[Route('', name: 'app_centre_teachers_index')]
    public function index(string $centreId): Response
    {
        $centre = $this->requireCentre($centreId);

        return $this->render('admin/centre_teacher/index.html.twig', ['centre' => $centre]);
    }

    #[Route('/añadir', name: 'app_centre_teachers_add', methods: ['POST'])]
    public function add(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentreWithActiveYear($centreId);
        $this->denyIfViewingPastYear($centre);

        if (!$this->isCsrfTokenValid('add_centre_teacher', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $username = trim($request->request->getString('username'));
        $teacher  = $username !== '' ? $this->teachers->findByUsername($username) : null;

        if ($teacher === null) {
            return $this->redirectToRoute('app_centre_teachers_register', [
                'centreId' => $centre->getId(),
                'username' => $username,
            ]);
        }

        $year = $centre->getActiveAcademicYear();
        if ($year !== null && !$year->getTeachers()->contains($teacher)) {
            $year->addTeacher($teacher);
            $this->em->flush();
            $this->addFlash('success', $this->t('centre_teachers.flash.added'));
        }

        return $this->redirectToRoute('app_centre_teachers_index', ['centreId' => $centre->getId()]);
    }

    #[Route('/importar', name: 'app_centre_teachers_import')]
    public function import(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentreWithActiveYear($centreId);
        $this->denyIfViewingPastYear($centre);

        if (!$request->isMethod('POST')) {
            return $this->render('admin/centre_teacher/import.html.twig', ['centre' => $centre]);
        }

        $year = $centre->getActiveAcademicYear();
        $user = $this->getUser();
        if ($year === null || !$user instanceof Teacher) {
            throw $this->createNotFoundException();
        }

        // ── Paso 2: confirmación de la vista previa ──────────────────────────
        if ($request->request->getString('import_confirmed') === '1') {
            if (!$this->isCsrfTokenValid('import_centre_teachers_confirm', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            // Taken (read and deleted) whatever follows: a confirmation cannot be repeated. Null if it is not this session's, or it expired.
            $content = $this->pendingImports->take($request->getSession(), self::IMPORT_KIND, $request->request->getString('import_id'));
            if ($content === null) {
                $this->addFlash('error', $this->t('centre_teachers.import.error.expired'));

                return $this->redirectToRoute('app_centre_teachers_import', ['centreId' => $centre->getId()]);
            }

            try {
                $parsed = $this->importer->parse($content);
            } catch (\InvalidArgumentException) {
                $this->addFlash('error', $this->t('centre_teachers.import.error.expired'));

                return $this->redirectToRoute('app_centre_teachers_import', ['centreId' => $centre->getId()]);
            }

            $summary = $this->importer->apply(
                $year,
                $this->importer->plan($year, $parsed['rows']),
                $this->stringList($request, 'usernames'),
                $request->request->getBoolean('import_email'),
                $request->request->getBoolean('remove_missing'),
                $this->stringList($request, 'remove_teachers'),
                $user,
            );
            $this->em->flush();

            $this->addFlash('success', $this->translator->trans('centre_teachers.import.flash.summary', [
                '%created%' => $summary['created'],
                '%added%'   => $summary['added'],
                '%emails%'  => $summary['emails'],
                '%removed%' => $summary['removed'],
                '%skipped%' => $parsed['skipped'],
            ], 'admin'));

            return $this->redirectToRoute('app_centre_teachers_index', ['centreId' => $centre->getId()]);
        }

        // ── Paso 1: subida del fichero → vista previa ────────────────────────
        if (!$this->isCsrfTokenValid('import_centre_teachers', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $file = $request->files->get('csv');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', $this->uploadLimits->fileProblem($file) ?? $this->t('centre_teachers.import.error.no_file'));

            return $this->render('admin/centre_teacher/import.html.twig', ['centre' => $centre]);
        }

        $content = (string) file_get_contents($file->getPathname());

        try {
            $parsed = $this->importer->parse($content);
        } catch (\InvalidArgumentException $e) {
            $missing = str_starts_with($e->getMessage(), 'missing:') ? substr($e->getMessage(), 8) : null;
            $this->addFlash('error', $missing !== null
                ? $this->t('centre_teachers.import.error.missing_column') . ' «' . $missing . '»'
                : $this->t('centre_teachers.import.error.empty_file'));

            return $this->redirectToRoute('app_centre_teachers_import', ['centreId' => $centre->getId()]);
        }

        $plan = $this->importer->plan($year, $parsed['rows']);

        // El fichero se guarda tal cual y se vuelve a leer al confirmar: lo que se aplica nunca depende
        // de datos reenviados por el formulario, solo de qué filas se marcan.
        $importId = $this->pendingImports->save($request->getSession(), self::IMPORT_KIND, $content);

        return $this->render('admin/centre_teacher/import_preview.html.twig', [
            'centre'     => $centre,
            'importId'   => $importId,
            'plan'       => $plan,
            'skipped'    => $parsed['skipped'],
            'hasEmail'   => array_filter($plan, static fn (TeacherImportRow $r): bool => $r->fillsEmail()) !== [],
            'candidates' => $this->importer->findRemovalCandidates($year, $plan, $user),
        ]);
    }

    /** @return list<string> */
    private function stringList(Request $request, string $key): array
    {
        return array_values(array_map(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
            $request->request->all($key),
        ));
    }

    #[Route('/registrar', name: 'app_centre_teachers_register')]
    public function register(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentreWithActiveYear($centreId);
        $this->denyIfViewingPastYear($centre);

        $errors = [];
        $values = [
            'first_name' => '',
            'last_name'  => '',
            'username'   => trim($request->query->getString('username')),
            'email'      => '',
            'password'   => '',
        ];
        $flags = ['admin' => false, 'active' => true, 'external' => true];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('register_centre_teacher', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $values = [
                'first_name' => trim($request->request->getString('first_name')),
                'last_name'  => trim($request->request->getString('last_name')),
                'username'   => trim($request->request->getString('username')),
                'email'      => trim($request->request->getString('email')),
                'password'   => $request->request->getString('password'),
            ];
            $flags = [
                'admin'    => false,
                'active'   => $request->request->has('active'),
                'external' => $request->request->getString('auth_method') === 'external',
            ];

            $errors = $this->validator->validate($values, !$flags['external']);

            if (empty($errors)) {
                $teacher = new Teacher(new PersonName($values['first_name'], $values['last_name']));
                $teacher->setUsername($values['username'])
                    ->setEmail($values['email'] !== '' ? $values['email'] : null)
                    ->setAdmin($flags['admin'])
                    ->setActive($flags['active'])
                    ->setExternal($flags['external']);

                if (!$flags['external']) {
                    $teacher->setPassword($this->hasher->hashPassword($teacher, $values['password']));
                }

                $this->em->persist($teacher);
                $centre->getActiveAcademicYear()?->addTeacher($teacher);
                $this->em->flush();

                $this->addFlash('success', $this->t('centre_teachers.flash.registered_and_added'));

                return $this->redirectToRoute('app_centre_teachers_index', ['centreId' => $centre->getId()]);
            }
        }

        return $this->render('admin/centre_teacher/register.html.twig', [
            'centre' => $centre,
            'errors' => $errors,
            'values' => $values,
            'flags'  => $flags,
        ]);
    }

    #[Route('/{teacherId}/quitar', name: 'app_centre_teachers_remove', methods: ['POST'])]
    public function remove(string $centreId, string $teacherId, Request $request): Response
    {
        $centre  = $this->requireCentreWithActiveYear($centreId);
        $this->denyIfViewingPastYear($centre);
        $teacher = $this->teachers->findById($teacherId);

        if ($teacher === null) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('remove_centre_teacher_' . $teacher->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $year = $centre->getActiveAcademicYear();
        if ($year !== null && $year->getTeachers()->contains($teacher)) {
            $year->removeTeacher($teacher);
            $this->em->flush();
        }

        $this->addFlash('success', $this->t('centre_teachers.flash.removed'));

        return $this->redirectToRoute('app_centre_teachers_index', ['centreId' => $centre->getId()]);
    }

    private function requireCentre(string $centreId): EducationalCentre
    {
        $centre = $this->centres->findById($centreId);
        if ($centre === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);

        return $centre;
    }

    private function requireCentreWithActiveYear(string $centreId): EducationalCentre
    {
        $centre = $this->requireCentre($centreId);
        if ($centre->getActiveAcademicYear() === null) {
            throw $this->createNotFoundException('No active academic year');
        }

        return $centre;
    }
}
