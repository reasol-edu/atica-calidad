<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApprovalStep;
use App\Entity\DocumentReviewNotificationEvent;
use App\Entity\DocumentReviewNotificationKind;
use App\Entity\DocumentRevision;
use App\Entity\Teacher;
use App\Repository\FormSubmissionRevisionRepository;
use App\Service\Approval\ApprovalCircuit;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * E-mails the people of the step of a circuit that starts waiting: when the document is sent, and each time the step before is decided.
 * Only those who hold it (ApprovalCircuit::teachersOf()), never whoever merely manages the folder: that they may decide it if need be
 * does not mean they are expected to.
 *
 * Each one's notifications.pending_review_notification_mode decides what happens: 'individual' sends right away, 'daily_digest' queues
 * a DocumentReviewNotificationEvent for SendDocumentReviewDigestHandler to pick up that night instead, 'disabled' does nothing. Only
 * one event row is queued per revision however many want the digest — the handler works out again whose turn it is.
 */
final class DocumentReviewNotifier
{
    public function __construct(
        private readonly ApprovalCircuit $circuit,
        private readonly FormSubmissionRevisionRepository $filled,
        private readonly AppSettingsInterface $settings,
        private readonly NotificationMailer $mailer,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Environment $twig,
    ) {}

    /** @param ?Teacher $except whoever has just acted: they know */
    public function notifyReviewers(DocumentRevision $revision, ?Teacher $except = null): void
    {
        $step      = $revision->getCurrentStep();
        $reviewers = array_filter($this->recipientsOf($revision), static fn (Teacher $t): bool => $except === null || !$t->getId()->equals($except->getId()));
        if ($step === null || $reviewers === []) {
            return;
        }
        $document = $revision->getDocument();
        $folder   = $document->getFolder();
        $centre   = $folder->getEducationalCentre();

        // The texts: a review (who asks for it), a step with a name of its own, or simply the approval.
        $text     = match (true) {
            $step->getName() !== '' => 'approval_step',
            $step->isReview()       => 'pending_review_reminder',
            default                 => 'pending_approval',
        };
        $bodyHtml = $this->twig->render('email/_pending_step_body.html.twig', ['document' => $document, 'folder' => $folder, 'step' => $step, 'sender' => $revision->getUploadedBy(), 'text' => $text]);
        $url      = $this->urlFor($revision, $step);

        $needsDigest = false;
        foreach ($reviewers as $reviewer) {
            $mode = $this->settings->getForTeacherInCentre('notifications.pending_review_notification_mode', $reviewer, $centre);
            if ($mode === 'daily_digest') {
                $needsDigest = true;

                continue;
            }
            if ($mode !== 'individual') {
                continue;
            }

            $this->mailer->send(
                $reviewer,
                $centre,
                $text === 'approval_step' ? 'approval_step_pending' : 'pending_review_reminder',
                $this->translator->trans("emails.{$text}.subject", [], 'emails'),
                $this->translator->trans("emails.{$text}.heading", ['%step%' => $step->getName()], 'emails'),
                $bodyHtml,
                $url,
                $this->translator->trans("emails.{$text}.cta", [], 'emails'),
            );
        }

        if ($needsDigest) {
            $this->em->persist(new DocumentReviewNotificationEvent($revision, DocumentReviewNotificationKind::PendingReview));
            $this->em->flush();
        }
    }

    /**
     * Whose turn it is with a pending revision.
     *
     * @return list<Teacher> public so SendDocumentReviewDigestHandler can work out again whom a queued event is for
     */
    public function recipientsOf(DocumentRevision $revision): array
    {
        $step = $revision->getCurrentStep();

        return $step === null ? [] : $this->circuit->teachersOf($step);
    }

    /** Where it is decided: a delivered form, in its own page; what is only one of the steps, in the queue; anything else, in its folder. */
    private function urlFor(DocumentRevision $revision, ApprovalStep $step): string
    {
        $id = $revision->getId()->toRfc4122();
        if ($step->getName() !== '' && $this->filled->findByRevision($revision) !== null) {
            return $this->urlGenerator->generate('app_form_revision_view', ['revisionId' => $id], UrlGeneratorInterface::ABSOLUTE_URL);
        }
        if ($step->isReview() || $revision->getSteps()->count() > 1) {
            return $this->urlGenerator->generate('app_review_queue', [], UrlGeneratorInterface::ABSOLUTE_URL);
        }
        $folder = $revision->getDocument()->getFolder();

        return $this->urlGenerator->generate('app_document_tree', [
            'section'  => $folder->getDocumentSection()->getId()->toRfc4122(),
            'folder'   => $folder->getId()->toRfc4122(),
            'document' => $revision->getDocument()->getId()->toRfc4122(),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
