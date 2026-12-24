<?php

declare(strict_types=1);

namespace App\Service\Form;

use App\Entity\DocumentRevision;
use App\Entity\FormApprovalStep;
use App\Entity\Teacher;
use App\Repository\SpecificProfileAssignmentRepository;
use App\Service\AppSettingsInterface;
use App\Service\NotificationMailer;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * E-mails the people of an approval step when it starts waiting for a decision (the document was delivered, or the step before was
 * approved). Only those who hold the step's profile — FormApprovalChain::holdsStepProfile(), which also applies the limit to the
 * element — never whoever merely manages the folder, as DocumentReviewNotifier does for plain reviews. Their own setting
 * `notifications.pending_review_notification_mode` applies: «disabled» sends nothing; the daily digest has no step to list (it
 * re-resolves reviewers from the folder's profiles), so anyone not «disabled» is told at once.
 */
final class FormStepNotifier
{
    public function __construct(
        private readonly FormApprovalChain $chain,
        private readonly SpecificProfileAssignmentRepository $assignments,
        private readonly AppSettingsInterface $settings,
        private readonly NotificationMailer $mailer,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Environment $twig,
    ) {}

    /**
     * Tells the people of the step now waiting, if any.
     *
     * @param Teacher|null $except whoever has just acted: they know
     *
     * @return int how many e-mails went out
     */
    public function notifyCurrentStep(DocumentRevision $revision, ?Teacher $except = null): int
    {
        $step = $this->chain->currentStep($revision);
        if ($step === null || $step->getProfile() === null) {
            return 0;
        }

        $document = $revision->getDocument();
        $centre   = $document->getFolder()->getEducationalCentre();
        $bodyHtml = $this->twig->render('email/_approval_step_body.html.twig', [
            'document' => $document,
            'folder'   => $document->getFolder(),
            'step'     => $step,
        ]);
        $actionUrl = $this->urlGenerator->generate('app_form_revision_view', ['revisionId' => $revision->getId()->toRfc4122()], UrlGeneratorInterface::ABSOLUTE_URL);

        $sent = 0;
        foreach ($this->recipients($step) as $teacher) {
            if ($except !== null && $teacher->getId()->equals($except->getId())) {
                continue;
            }
            if ($this->settings->getForTeacherInCentre('notifications.pending_review_notification_mode', $teacher, $centre) === 'disabled') {
                continue;
            }
            $sent += (int) $this->mailer->send(
                $teacher,
                $centre,
                'approval_step_pending',
                $this->translator->trans('emails.approval_step.subject', [], 'emails'),
                $this->translator->trans('emails.approval_step.heading', ['%step%' => $step->getName()], 'emails'),
                $bodyHtml,
                $actionUrl,
                $this->translator->trans('emails.approval_step.cta', [], 'emails'),
            );
        }

        return $sent;
    }

    /** @return list<Teacher> */
    private function recipients(FormApprovalStep $step): array
    {
        $profile = $step->getProfile();
        if ($profile === null) {
            return [];
        }

        return array_values(array_filter(
            $this->assignments->findTeachersHoldingProfileAndListItem($profile, null),
            fn (Teacher $teacher): bool => $this->chain->holdsStepProfile($teacher, $step),
        ));
    }
}
