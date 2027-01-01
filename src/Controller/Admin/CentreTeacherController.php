<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\TranslatorTrait;
use App\Controller\PastYearGuardTrait;
use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\AcademicYear;
use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use App\Repository\TeacherRepository;
use App\Repository\TeacherSubstitutionRepository;
use App\Service\AcademicYearActivator;
use App\Service\CentreTeacherImporter;
use App\Service\DateInput;
use App\Service\PendingImportStore;
use App\Service\TeacherAccountValidator;
use App\Service\TeacherImportRow;
use App\Service\TeacherReplacement;
use App\Service\TeacherReplacementException;
use App\Service\TenantContext;
use App\Service\UploadLimits;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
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
        private readonly TeacherReplacement $replacement,
        private readonly TeacherSubstitutionRepository $substitutions,
        private readonly AcademicYearActivator $activator,
        private readonly ClockInterface $clock,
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

        $replacesId = trim($request->request->getString('replaces'));

        if ($teacher === null) {
            return $this->redirectToRoute('app_centre_teachers_register', [
                'centreId' => $centre->getId(),
                'username' => $username,
                'replaces' => $replacesId,
            ]);
        }

        $year = $centre->getActiveAcademicYear();
        if ($year !== null && !$year->getTeachers()->contains($teacher)) {
            $replaced = $this->findReplacedTeacher($year, $replacesId);
            $year->addTeacher($teacher);
            $error = $replaced !== null ? $this->startReplacement($year, $teacher, $replaced) : null;
            $this->em->flush();
            $this->addFlash('success', $this->t('centre_teachers.flash.added'));
            if ($error !== null) {
                $this->addFlash('error', $error);
            }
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

            // Con el curso bloqueado, como al sustituir desde el listado: nadie más puede dejar otro sustituto a la vez.
            $summary = $this->em->wrapInTransaction(function () use ($centre, $year, $parsed, $request, $user): ?array {
                if (!$this->activator->lockActive($centre, $year)) {
                    return null;
                }

                return $this->importer->apply(
                    $year,
                    $this->importer->plan($year, $parsed['rows']),
                    $this->stringList($request, 'usernames'),
                    $request->request->getBoolean('import_email'),
                    $request->request->getBoolean('remove_missing'),
                    $this->stringList($request, 'remove_teachers'),
                    $user,
                    $this->replacementsFromRequest($request),
                );
            });
            if ($summary === null) {
                $this->addFlash('error', $this->t('centre_teachers.import.error.active_year_changed'));

                return $this->redirectToRoute('app_centre_teachers_import', ['centreId' => $centre->getId()]);
            }

            $this->addFlash('success', $this->translator->trans('centre_teachers.import.flash.summary', [
                '%created%'  => $summary['created'],
                '%added%'    => $summary['added'],
                '%replaced%' => $summary['replaced'],
                '%emails%'   => $summary['emails'],
                '%removed%'  => $summary['removed'],
                '%skipped%'  => $parsed['skipped'],
            ], 'admin'));
            foreach ($summary['replacementErrors'] as $replacementError) {
                $this->addFlash('error', $this->replacementError($replacementError));
            }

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

    /**
     * Los «sustituye a» de la vista previa: usuario del docente que se incorpora => id del docente al que sustituye.
     *
     * @return array<string, string>
     */
    private function replacementsFromRequest(Request $request): array
    {
        $replacements = [];
        foreach ($request->request->all('replaces') as $username => $teacherId) {
            if (\is_string($teacherId) && trim($teacherId) !== '') {
                $replacements[(string) $username] = trim($teacherId);
            }
        }

        return $replacements;
    }

    /** El docente del curso al que sustituye uno nuevo (nulo si no se ha elegido o no es del curso). */
    private function findReplacedTeacher(AcademicYear $year, string $teacherId): ?Teacher
    {
        return $teacherId !== '' ? $this->teachers->findByAcademicYearAndId($year, $teacherId) : null;
    }

    private function currentTeacher(): ?Teacher
    {
        $user = $this->getUser();

        return $user instanceof Teacher ? $user : null;
    }

    private function replacementError(TeacherReplacementException $e): string
    {
        return $this->translator->trans($e->getMessage(), $e->parameters(), 'admin');
    }

    /**
     * Registra que el docente nuevo sustituye a otro, le copia lo que tenía, avisa de lo copiado y guarda. Con el curso bloqueado, dos
     * personas que lo hagan a la vez no pueden dejar dos sustitutos para el mismo docente.
     *
     * @return string|null el motivo por el que no se puede registrar la sustitución (lo demás se guarda igualmente)
     */
    private function startReplacement(AcademicYear $year, Teacher $new, Teacher $replaced, ?\DateTimeImmutable $startsOn = null, bool $adopt = false): ?string
    {
        // La excepción no sale de la transacción: si saliera, se cerraría el EntityManager.
        $result = $this->em->wrapInTransaction(function () use ($year, $new, $replaced, $startsOn, $adopt): array|string {
            if (!$this->activator->lockActive($year->getEducationalCentre(), $year)) {
                return $this->t('centre_teachers.replace.error.active_year_changed');
            }
            try {
                return $this->replacement->start($replaced, $new, $year, $this->currentTeacher(), $startsOn, $adopt);
            } catch (TeacherReplacementException $e) {
                return $this->replacementError($e);
            }
        });
        if (\is_string($result)) {
            return $result;
        }

        $this->addFlash('success', $this->translator->trans('centre_teachers.flash.replacement_copied', [
            '%name%'             => $replaced->getName()->full(),
            '%date%'             => $result['since']->format('d/m/Y'),
            '%assignments%'      => $result['assignments'],
            '%lists%'            => $result['lists'],
            '%responsibilities%' => $result['responsibilities'],
        ], 'admin'));
        if ($result['withheld'] > 0) {
            $this->addFlash('error', $this->translator->trans('centre_teachers.flash.replacement_withheld', [
                '%count%'      => $result['withheld'],
                '%substitute%' => $new->getName()->full(),
            ], 'admin'));
        }

        return null;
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

        $registerYear    = $centre->getActiveAcademicYear();
        // Al enviar solo cuenta el formulario: la dirección conserva el docente con que se llegó, aunque se haya vaciado el campo.
        $replacesId      = trim(($request->isMethod('POST') ? $request->request : $request->query)->getString('replaces'));
        $replacedTeacher = $registerYear !== null ? $this->findReplacedTeacher($registerYear, $replacesId) : null;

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
                $error = $registerYear !== null && $replacedTeacher !== null ? $this->startReplacement($registerYear, $teacher, $replacedTeacher) : null;
                $this->em->flush();

                $this->addFlash('success', $this->t('centre_teachers.flash.registered_and_added'));
                if ($error !== null) {
                    $this->addFlash('error', $error);
                }

                return $this->redirectToRoute('app_centre_teachers_index', ['centreId' => $centre->getId()]);
            }
        }

        return $this->render('admin/centre_teacher/register.html.twig', [
            'centre' => $centre,
            'errors' => $errors,
            'values' => $values,
            'flags'  => $flags,
            'replacedTeacher' => $replacedTeacher,
        ]);
    }

    /**
     * «Sustituir»: el docente (ya del curso) hereda una copia de los perfiles, listas y responsabilidades de otro docente del curso al
     * que sustituye.
     */
    #[Route('/{teacherId}/sustituir', name: 'app_centre_teachers_replace', methods: ['GET', 'POST'])]
    public function replace(string $centreId, string $teacherId, Request $request): Response
    {
        $centre  = $this->requireCentreWithActiveYear($centreId);
        $this->denyIfViewingPastYear($centre);
        $teacher = $this->teachers->findById($teacherId);

        $year = $centre->getActiveAcademicYear();
        if ($teacher === null || $year === null || !$year->getTeachers()->contains($teacher)) {
            throw $this->createNotFoundException();
        }

        $error    = null;
        $replaced = null;
        $today    = $this->clock->now()->format('Y-m-d');
        $startsOn = $today;
        $adopt    = false;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('replace_centre_teacher_' . $teacherId, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $replaced = $this->findReplacedTeacher($year, trim($request->request->getString('replaces')));
            $startsOn = trim($request->request->getString('starts_on')) ?: $today;
            $adopt    = $request->request->getBoolean('adopt');
            $day      = DateInput::parse($startsOn);
            $error    = match (true) {
                $replaced === null || $replaced === $teacher => $this->t('centre_teachers.replace.error.required'),
                $day === null                                => $this->t('centre_teachers.replace.error.date'),
                // Con la fecha de hoy (la que trae el formulario) una sustitución ya empezada conserva la suya.
                default                                      => $this->startReplacement($year, $teacher, $replaced, $startsOn === $today ? null : $day, $adopt),
            };
            if ($error === null) {
                return $this->redirectToRoute('app_centre_teachers_index', ['centreId' => $centre->getId()]);
            }
        }

        return $this->render('admin/centre_teacher/replace.html.twig', [
            'centre'   => $centre,
            'teacher'  => $teacher,
            'error'    => $error,
            'replaced' => $replaced,
            'startsOn' => $startsOn,
            'today'    => $today,
            'adopt'    => $adopt,
        ]);
    }

    /**
     * «Gestionar sustitución» del docente sustituido: qué tiene su sustituto/a y de dónde le viene, corregir desde cuándo le sustituye y
     * terminarla. El sustituido puede no estar ya en el curso.
     */
    #[Route('/{teacherId}/sustitucion', name: 'app_centre_teachers_replacement', methods: ['GET', 'POST'])]
    public function manageReplacement(string $centreId, string $teacherId, Request $request): Response
    {
        $centre = $this->requireCentreWithActiveYear($centreId);
        $this->denyIfViewingPastYear($centre);
        $teacher = $this->teachers->findById($teacherId);
        $year    = $centre->getActiveAcademicYear();
        if ($teacher === null || $year === null) {
            throw $this->createNotFoundException();
        }

        $error    = null;
        $startsOn = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('change_replacement_' . $teacherId, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $startsOn = trim($request->request->getString('starts_on'));
            $day      = DateInput::parse($startsOn);
            $changed  = $day === null
                ? $this->t('centre_teachers.replace.error.date')
                : $this->em->wrapInTransaction(function () use ($teacher, $year, $day): Teacher|string|null {
                    $this->em->lock($year, LockMode::PESSIMISTIC_WRITE);
                    try {
                        return $this->replacement->changeStart($teacher, $year, $day);
                    } catch (TeacherReplacementException $e) {
                        return $this->replacementError($e);
                    }
                });
            if (\is_string($changed)) {
                $error = $changed;
            } elseif ($changed !== null) {
                $this->addFlash('success', $this->translator->trans('centre_teachers.replacement.flash.date_changed', [
                    '%name%'       => $teacher->getName()->full(),
                    '%substitute%' => $changed->getName()->full(),
                    '%date%'       => $day->format('d/m/Y'),
                ], 'admin'));

                return $this->redirectToRoute('app_centre_teachers_replacement', ['centreId' => $centre->getId(), 'teacherId' => $teacherId]);
            }
        }

        $stacks       = $this->substitutions->findOpenStacks($year);
        $substitution = $stacks->over($teacher)[0] ?? null;
        if ($substitution === null) {
            $this->addFlash('error', $this->translator->trans('centre_teachers.replacement.flash.not_replaced', ['%name%' => $teacher->getName()->full()], 'admin'));

            return $this->redirectToRoute('app_centre_teachers_index', ['centreId' => $centre->getId()]);
        }

        return $this->render('admin/centre_teacher/replacement.html.twig', [
            'centre'       => $centre,
            'replaced'     => $teacher,
            'substitution' => $substitution,
            'breakdown'    => $this->replacement->breakdown($teacher, $year),
            // Si al sustituto/a también le sustituyen, quien hace el trabajo ahora mismo es otra persona.
            'next'         => $stacks->over($substitution->getSubstitute())[0] ?? null,
            'startsOn'     => $startsOn ?? $substitution->getStartsOn()->format('Y-m-d'),
            'today'        => $this->clock->now()->format('Y-m-d'),
            'error'        => $error,
            'ending'       => $this->replacement->ending($teacher, $year, $this->currentTeacher()),
        ]);
    }

    /**
     * «Terminar sustitución» del docente sustituido: vuelve un día y a quienes llegaron después se les quita lo que se les añadió. El
     * formulario decide qué pasa a quien vuelve, qué deja de tener y quién deja el curso.
     */
    #[Route('/{teacherId}/terminar-sustitucion', name: 'app_centre_teachers_end_replacement', methods: ['POST'])]
    public function endReplacement(string $centreId, string $teacherId, Request $request): Response
    {
        $centre = $this->requireCentreWithActiveYear($centreId);
        $this->denyIfViewingPastYear($centre);
        $teacher = $this->teachers->findById($teacherId);
        $year    = $centre->getActiveAcademicYear();
        if ($teacher === null || $year === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('end_replacement_' . $teacherId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $manage   = $this->redirectToRoute('app_centre_teachers_replacement', ['centreId' => $centre->getId(), 'teacherId' => $teacherId]);
        $returned = trim($request->request->getString('ended_on'));
        $day      = DateInput::parse($returned);
        if ($returned !== '' && $day === null) {
            $this->addFlash('error', $this->t('centre_teachers.replace.error.date'));

            return $manage;
        }

        $ended = $this->em->wrapInTransaction(function () use ($teacher, $year, $day, $request): array|string|null {
            $this->em->lock($year, LockMode::PESSIMISTIC_WRITE);
            try {
                return $this->replacement->end(
                    $teacher,
                    $year,
                    $this->currentTeacher(),
                    $day,
                    $this->stringList($request, 'pass'),
                    $this->stringList($request, 'drop'),
                    $this->stringList($request, 'leave'),
                );
            } catch (TeacherReplacementException $e) {
                return $this->replacementError($e);
            }
        });

        if (\is_string($ended)) {
            $this->addFlash('error', $ended);

            return $manage;
        }
        if ($ended === null) {
            $this->addFlash('error', $this->translator->trans('centre_teachers.replacement.flash.not_replaced', ['%name%' => $teacher->getName()->full()], 'admin'));
        } else {
            $this->addFlash('success', $this->translator->trans('centre_teachers.replacement.flash.ended', [
                '%name%'       => $teacher->getName()->full(),
                '%substitute%' => $ended['substitute']->getName()->full(),
                '%removed%'    => $ended['removed'],
            ], 'admin'));
            foreach (['passed', 'dropped'] as $decision) {
                if ($ended[$decision] > 0) {
                    $this->addFlash('success', $this->translator->trans('centre_teachers.replacement.flash.' . $decision, [
                        '%name%'  => $teacher->getName()->full(),
                        '%count%' => $ended[$decision],
                    ], 'admin'));
                }
            }
            foreach (['left' => 'success', 'staying' => 'error'] as $who => $type) {
                if ($ended[$who] !== []) {
                    $this->addFlash($type, $this->translator->trans('centre_teachers.replacement.flash.' . $who, [
                        '%names%' => implode(', ', array_map(static fn (Teacher $t): string => $t->getName()->full(), $ended[$who])),
                    ], 'admin'));
                }
            }
        }

        return $this->redirectToRoute('app_centre_teachers_index', ['centreId' => $centre->getId()]);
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
            // Si estaba sustituyendo a alguien, la sustitución termina con su marcha o pasa a quien le sustituya a él.
            $ended = $this->em->wrapInTransaction(function () use ($teacher, $year): array {
                $this->em->lock($year, LockMode::PESSIMISTIC_WRITE);
                $ended = $this->replacement->endAllBy($teacher, $year, $this->currentTeacher());
                $year->removeTeacher($teacher);

                return $ended;
            });
            $message = 'centre_teachers.replacement.flash.' . ($ended['heir'] === null ? 'ended_on_removal' : 'handed_over');
            foreach ($ended['replaced'] as $replaced) {
                $this->addFlash('success', $this->translator->trans($message, [
                    '%name%'       => $replaced->getName()->full(),
                    '%substitute%' => $ended['heir']?->getName()->full() ?? '',
                ], 'admin'));
            }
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
