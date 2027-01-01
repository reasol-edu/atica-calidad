<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\TranslatorTrait;
use App\Entity\AcademicYear;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Pagination\Paginator;
use App\Repository\TeacherRepository;
use App\Repository\TeacherSubstitutionRepository;
use App\Service\TeacherAccountValidator;
use App\Service\TeacherReplacement;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin/docentes')]
#[IsGranted('ROLE_ADMIN')]
class TeacherController extends AbstractController
{
    use TranslatorTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TeacherRepository $teachers,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TranslatorInterface $translator,
        private readonly \App\Repository\FormSubmissionRepository $formSubmissions,
        private readonly \Psr\Log\LoggerInterface $logger,
        private readonly \App\Service\ActivityLogger $activityLogger,
        private readonly TeacherAccountValidator $validator,
        private readonly TeacherReplacement $replacement,
        private readonly TeacherSubstitutionRepository $substitutions,
    ) {}

    #[Route('', name: 'app_admin_teachers_index')]
    public function index(): Response
    {
        return $this->render('admin/teacher/index.html.twig');
    }

    #[Route('/nuevo', name: 'app_admin_teachers_new')]
    public function new(Request $request): Response
    {
        $errors = [];
        $values = ['first_name' => '', 'last_name' => '', 'username' => '', 'email' => '', 'password' => ''];
        $flags  = ['admin' => false, 'active' => true, 'external' => false, 'force_password_change' => false];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('new_teacher', $request->request->getString('_token'))) {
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
                'admin'    => $request->request->getString('admin') === 'yes',
                'active'   => $request->request->getString('active') === 'yes',
                'external' => $request->request->getString('auth_method') === 'external',
            ];
            $flags['force_password_change'] = !$flags['external']
                && $request->request->getString('force_password_change') === 'yes';

            $errors = $this->validator->validate($values, !$flags['external']);

            if (empty($errors)) {
                $teacher = new Teacher(new PersonName($values['first_name'], $values['last_name']));
                $teacher->setUsername($values['username'])
                    ->setEmail($values['email'] !== '' ? $values['email'] : null)
                    ->setAdmin($flags['admin'])
                    ->setActive($flags['active'])
                    ->setExternal($flags['external'])
                    ->setForcePasswordChange($flags['force_password_change']);

                if (!$flags['external']) {
                    $teacher->setPassword($this->hasher->hashPassword($teacher, $values['password']));
                }

                $this->em->persist($teacher);
                $this->em->flush();

                $this->addFlash('success', $this->t('teacher.flash.created'));

                return $this->redirectToRoute('app_admin_teachers_index');
            }
        }

        return $this->render('admin/teacher/new.html.twig', [
            'errors' => $errors,
            'values' => $values,
            'flags'  => $flags,
        ]);
    }

    #[Route('/{id}', name: 'app_admin_teachers_edit')]
    public function edit(string $id, Request $request): Response
    {
        $teacher = $this->teachers->findById($id);
        if ($teacher === null) {
            throw $this->createNotFoundException();
        }

        $currentUser = $this->getUser();
        $isCurrentUser = $currentUser instanceof Teacher && $currentUser->getId()->toRfc4122() === $id;

        $errors = [];
        $values = [
            'first_name' => $teacher->getName()->getFirstName(),
            'last_name'  => $teacher->getName()->getLastName(),
            'username'   => $teacher->getUsername(),
            'email'      => $teacher->getEmail() ?? '',
            'password'   => '',
        ];
        $flags = [
            'admin'    => $teacher->isAdmin(),
            'active'   => $teacher->isActive(),
            'external' => $teacher->isExternal(),
            'force_password_change' => $teacher->isForcePasswordChange(),
        ];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('edit_teacher_' . $id, $request->request->getString('_token'))) {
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
                'admin'    => $request->request->getString('admin') === 'yes',
                'active'   => $request->request->getString('active') === 'yes',
                'external' => $request->request->getString('auth_method') === 'external',
            ];
            $flags['force_password_change'] = !$flags['external']
                && $request->request->getString('force_password_change') === 'yes';

            if ($isCurrentUser) {
                $selfProtectionErrors = [];

                if (!$flags['admin']) {
                    $selfProtectionErrors[] = $this->t('teacher.flash.demote_self_error');
                }

                if (!$flags['active']) {
                    $selfProtectionErrors[] = $this->t('teacher.flash.deactivate_self_error');
                }

                if ($selfProtectionErrors !== []) {
                    foreach ($selfProtectionErrors as $message) {
                        $this->addFlash('error', $message);
                    }

                    return $this->redirectToRoute('app_admin_teachers_edit', ['id' => $id]);
                }
            }

            $errors = $this->validator->validate($values, false, $teacher);

            if (empty($errors)) {
                $teacher->setName(new PersonName($values['first_name'], $values['last_name']))
                    ->setUsername($values['username'])
                    ->setEmail($values['email'] !== '' ? $values['email'] : null)
                    ->setAdmin($flags['admin'])
                    ->setActive($flags['active'])
                    ->setExternal($flags['external'])
                    ->setForcePasswordChange($flags['force_password_change']);

                if ($values['password'] !== '') {
                    $teacher->setPassword($this->hasher->hashPassword($teacher, $values['password']));
                }

                $this->em->flush();

                $this->addFlash('success', $this->t('teacher.flash.saved'));

                return $this->redirectToRoute('app_admin_teachers_edit', ['id' => $id]);
            }
        }

        return $this->render('admin/teacher/edit.html.twig', [
            'teacher'         => $teacher,
            'errors'          => $errors,
            'values'          => $values,
            'flags'           => $flags,
            'is_current_user' => $isCurrentUser,
        ]);
    }

    /**
     * A teacher who lost the phone and the recovery codes: two-step verification goes off (logged), and they log in with the
     * password alone — setting it up again if the platform requires it of them.
     */
    #[Route('/{id}/restablecer-verificacion', name: 'app_admin_teachers_reset_two_factor', methods: ['POST'])]
    public function resetTwoFactor(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('reset_two_factor_' . $id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $teacher = $this->teachers->findById($id);
        if ($teacher === null) {
            throw $this->createNotFoundException();
        }
        $teacher->disableTotp();
        $this->em->flush();
        $this->activityLogger->record('two_factor.reset', ['teacher' => $teacher->getUsername()]);
        $this->addFlash('success', $this->t('teacher.two_factor.flash_reset'));

        return $this->redirectToRoute('app_admin_teachers_edit', ['id' => $id]);
    }

    #[Route('/{id}/eliminar', name: 'app_admin_teachers_delete', methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('delete_teacher_' . $id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $teacher = $this->teachers->findById($id);
        if ($teacher === null) {
            throw $this->createNotFoundException();
        }

        $currentUser = $this->getUser();
        if ($currentUser instanceof Teacher && $currentUser->getId()->toRfc4122() === $id) {
            $this->addFlash('error', $this->t('teacher.flash.delete_self_error'));

            return $this->redirectToRoute('app_admin_teachers_index');
        }

        // Their own forms (Individual scope, drafts too) hold them by a foreign key: say which, rather than the generic error.
        $owed = $this->formSubmissions->findActivitiesOwedBy($teacher);
        if ($owed !== []) {
            $this->addFlash('error', str_replace('%activities%', implode('; ', $owed), $this->t('teacher.flash.delete_has_forms')));

            return $this->redirectToRoute('app_admin_teachers_index');
        }

        try {
            // Outside the transaction: in MySQL the first thing read inside sets what is seen until its end, and that has to be the lock.
            $years = $this->substitutions->findYearsWithOpenInvolving($teacher);
            $this->em->wrapInTransaction(function () use ($teacher, $years, $currentUser): void {
                $this->endSubstitutionsOf($teacher, $years, $currentUser instanceof Teacher ? $currentUser : null);
                $this->em->remove($teacher);
            });

            $this->addFlash('success', $this->t('teacher.flash.deleted'));
        } catch (\Exception $e) {
            // Usually data of theirs that is kept (revisions uploaded…): said generically, but recorded with what it was.
            $this->logger->notice('Teacher deletion refused: {reason}', ['reason' => $e->getMessage(), 'exception' => $e]);
            $this->addFlash('error', $this->t('teacher.flash.delete_error'));
        }

        return $this->redirectToRoute('app_admin_teachers_index');
    }

    /**
     * Ends what the teacher was replacing and who was replacing them, in every centre: the record of what each substitute was given is
     * deleted with the account, and they would keep it for good.
     *
     * @param list<AcademicYear> $years those with any: all are locked before reading a substitution
     */
    private function endSubstitutionsOf(Teacher $teacher, array $years, ?Teacher $actor): void
    {
        foreach ($years as $year) {
            $this->em->lock($year->getEducationalCentre()->getActiveAcademicYear() ?? $year, LockMode::PESSIMISTIC_WRITE);
        }
        foreach ($years as $year) {
            $this->replacement->endAllBy($teacher, $year, $actor);
            $this->em->flush();
            $this->replacement->end($teacher, $year, $actor);
            $this->em->flush();
        }
    }
}
