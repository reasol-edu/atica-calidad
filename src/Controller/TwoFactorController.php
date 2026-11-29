<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Teacher;
use App\Security\TwoFactor\TwoFactorEnrolment;
use App\Security\TwoFactor\TwoFactorPolicy;
use App\Service\ActivityLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * «Mi perfil → Verificación en dos pasos» (optional: only while the setting «security.two_factor» is not off): set it up with the
 * QR code and a first code; turn it off or get new recovery codes, both only after giving a current code (or a recovery code) — a
 * session left open must not be enough to take it away.
 */
#[Route('/perfil/verificacion-en-dos-pasos')]
#[IsGranted('ROLE_TEACHER')]
final class TwoFactorController extends AbstractController
{
    private const string PENDING_SECRET = 'two_factor.pending_secret';

    public function __construct(
        private readonly TwoFactorPolicy $policy,
        private readonly TwoFactorEnrolment $enrolment,
        private readonly EntityManagerInterface $em,
        private readonly ActivityLogger $activityLogger,
        private readonly TranslatorInterface $translator,
        #[\Symfony\Component\DependencyInjection\Attribute\Target('two_factor.limiter')]
        private readonly \Symfony\Component\RateLimiter\RateLimiterFactoryInterface $limiter,
        private readonly \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher,
        private readonly \App\Service\SenecaAuthenticatorService $seneca,
    ) {}

    #[Route('', name: 'app_profile_two_factor', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $teacher = $this->teacher();

        return $this->page($request, $teacher);
    }

    #[Route('/activar', name: 'app_profile_two_factor_enable', methods: ['POST'])]
    public function enable(Request $request): Response
    {
        $teacher = $this->teacher();
        $this->checkToken($request, 'two_factor_enable');
        $secret = $request->getSession()->get(self::PENDING_SECRET);
        if ($teacher->isTotpAuthenticationEnabled() || !is_string($secret)) {
            return $this->redirectToRoute('app_profile_two_factor');
        }
        if (!$this->attemptAllowed($teacher)) {
            return $this->page($request, $teacher, error: 'two_factor.error.too_many');
        }
        // The password too: on a computer left with a session open, someone else must not tie the account to their own phone.
        if (!$this->isPasswordValid($teacher, $request->request->getString('password'))) {
            return $this->page($request, $teacher, error: 'two_factor.error.password');
        }
        if (!$this->enrolment->verifyNew($secret, $request->request->getString('code'))) {
            return $this->page($request, $teacher, error: 'two_factor.error.code');
        }

        $codes = $this->enrolment->enable($teacher, $secret);
        $this->em->flush();
        $request->getSession()->remove(self::PENDING_SECRET);
        $this->activityLogger->record('two_factor.enabled');

        return $this->page($request, $teacher, codes: $codes);
    }

    #[Route('/codigos', name: 'app_profile_two_factor_codes', methods: ['POST'])]
    public function regenerate(Request $request): Response
    {
        $teacher = $this->teacher();
        $this->checkToken($request, 'two_factor_codes');
        if (!$teacher->isTotpAuthenticationEnabled()) {
            return $this->redirectToRoute('app_profile_two_factor');
        }
        if (!$this->attemptAllowed($teacher)) {
            return $this->page($request, $teacher, error: 'two_factor.error.too_many');
        }
        if (!$this->enrolment->verifyCurrent($teacher, $request->request->getString('code'))) {
            return $this->page($request, $teacher, error: 'two_factor.error.code');
        }

        $codes = $this->enrolment->regenerateBackupCodes($teacher);
        $this->em->flush();
        $this->activityLogger->record('two_factor.codes_regenerated');

        return $this->page($request, $teacher, codes: $codes);
    }

    #[Route('/desactivar', name: 'app_profile_two_factor_disable', methods: ['POST'])]
    public function disable(Request $request): Response
    {
        $teacher = $this->teacher();
        $this->checkToken($request, 'two_factor_disable');
        if (!$teacher->isTotpAuthenticationEnabled() || $this->policy->isRequiredFor($teacher)) {
            return $this->redirectToRoute('app_profile_two_factor');
        }
        if (!$this->attemptAllowed($teacher)) {
            return $this->page($request, $teacher, error: 'two_factor.error.too_many');
        }
        if (!$this->enrolment->verifyCurrent($teacher, $request->request->getString('code'))) {
            return $this->page($request, $teacher, error: 'two_factor.error.code');
        }

        $teacher->disableTotp();
        $this->em->flush();
        $this->activityLogger->record('two_factor.disabled');
        $this->addFlash('success', $this->translator->trans('two_factor.flash.disabled', [], 'messages'));

        return $this->redirectToRoute('app_profile_two_factor');
    }

    /** @param list<string>|null $codes recovery codes just made, shown this once */
    private function page(Request $request, Teacher $teacher, ?string $error = null, ?array $codes = null): Response
    {
        $setup = null;
        if (!$teacher->isTotpAuthenticationEnabled() && $this->policy->isAvailable()) {
            // The secret being set up is kept in the session until it is confirmed, so reloading shows the same QR.
            $secret = $request->getSession()->get(self::PENDING_SECRET);
            if (!is_string($secret)) {
                $secret = $this->enrolment->newSecret();
                $request->getSession()->set(self::PENDING_SECRET, $secret);
            }
            $setup = ['qr' => $this->enrolment->qrCode($teacher, $secret), 'secret' => trim(chunk_split($secret, 4, ' '))];
        }

        return $this->render('profile/two_factor.html.twig', [
            'teacher'   => $teacher,
            'available' => $this->policy->isAvailable(),
            'required'  => $this->policy->isRequiredFor($teacher),
            'setup'     => $setup,
            'codes'     => $codes,
            'error'     => $error,
        ], new Response(status: $error === null ? 200 : 422));
    }

    /**
     * The same limit as the code at login (TwoFactorAttemptLimiter: five tries per user every fifteen minutes): an open session must
     * not be enough to guess a code here either. Counted on every try; not reset by a right one (a few a day is all this page needs).
     */
    private function attemptAllowed(Teacher $teacher): bool
    {
        return $this->limiter->create($teacher->getUserIdentifier())->consume()->isAccepted();
    }

    /** The account's password: its own, or Séneca's for an account that logs in through Séneca. */
    private function isPasswordValid(Teacher $teacher, string $password): bool
    {
        if ($password === '') {
            return false;
        }
        if ($teacher->isExternal()) {
            try {
                return $this->seneca->isEnabled() && $this->seneca->checkUserCredentials($teacher->getUsername(), $password);
            } catch (\Throwable) {
                return false;
            }
        }

        return $this->hasher->isPasswordValid($teacher, $password);
    }

    private function teacher(): Teacher
    {
        $teacher = $this->getUser();
        if (!$teacher instanceof Teacher) {
            throw $this->createAccessDeniedException();
        }

        return $teacher;
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }
}
