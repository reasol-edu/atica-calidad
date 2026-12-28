<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\CurrentCentre;
use App\Entity\Activity;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ActivityWindowBlock;
use App\Repository\ActivityRepository;
use App\Repository\DocumentRevisionRepository;
use App\Security\Voter\EducationalCentreVoter;
use App\Security\Voter\FolderVoter;
use App\Service\ActivityLogger;
use App\Service\ActivityPendingOwnersFinder;
use App\Service\ActivitySubmissionSlotBuilder;
use App\Service\ActivityWindowChecker;
use App\Service\Approval\ApprovalCircuit;
use App\Service\DocumentCreationService;
use App\Service\DocumentRevisionReviewer;
use App\Service\DocumentTreeAccessChecker;
use App\Service\SlotResponsibility;
use App\Service\UploadLimits;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Actividades": the index page (mounts MyActivitiesComponent or, in "Todas",
 * ActivityBrowserComponent), the upload route, and the two
 * actions on the activity as a whole: reviewing several submissions at once and reminding whoever
 * is still pending. Everything that happens to one submission's Document once it exists —
 * new revision, download, approve, reject — reuses FolderController's own routes unchanged (see
 * its class docblock): a submission IS a Document in the activity's folder, not a separate kind of
 * thing, so there's nothing document-specific to duplicate here beyond creating the first one with
 * a server-computed name instead of one typed by the uploader.
 */
#[Route('/actividades')]
class ActivityController extends AbstractController
{
    use TranslatorTrait;

    /** Longest message a manual reminder can carry, in characters. */
    private const MAX_REMINDER_MESSAGE = 1000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly ActivityRepository $activities,
        private readonly DocumentTreeAccessChecker $access,
        private readonly ActivitySubmissionSlotBuilder $slotBuilder,
        private readonly DocumentCreationService $documentCreation,
        private readonly ActivityLogger $activityLogger,
        private readonly ActivityWindowChecker $windowChecker,
        private readonly DocumentRevisionRepository $revisions,
        private readonly DocumentRevisionReviewer $reviewer,
        private readonly ApprovalCircuit $circuit,
        private readonly ActivityPendingOwnersFinder $pendingOwners,
        #[\Symfony\Component\DependencyInjection\Attribute\Target('activity_reminder')]
        private readonly RateLimiterFactoryInterface $activityReminderLimiter,
        private readonly UploadLimits $uploadLimits,
        private readonly SlotResponsibility $responsibility,
        private readonly \App\Service\ActivityReminderSender $reminderSender,
        private readonly \App\Service\ActivitySlots $activitySlots,
        private readonly \App\Service\DocumentReviewNotifier $reviewNotifier,
    ) {}

    /**
     * Approves or rejects, in one go, the pending submissions ticked in the activity's review
     * box (_activity_bulk_review.html.twig), with one shared comment. Only revisions still pending
     * in the activity's own folder are touched — any other id is ignored, never trusted.
     */
    #[Route('/{activityId}/revisar', name: 'app_activity_bulk_review', methods: ['POST'])]
    public function bulkReview(string $activityId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $activity = $this->requireActivity($activityId, $centre);
        $teacher  = $this->requireTeacher();
        $folder   = $activity->getFolder();
        if ($folder === null) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(FolderVoter::REVIEW, $folder);

        if (!$this->isCsrfTokenValid('activity_bulk_review_' . $activityId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $decision = $request->request->getString('decision');
        if (!\in_array($decision, ['approve', 'reject'], true)) {
            throw $this->createNotFoundException();
        }

        $selected = array_filter($request->request->all('revisions'), 'is_string');
        $result   = $request->request->getString('reviewResult');
        $count    = 0;
        foreach ($this->revisions->findPendingReviewByFolder($folder) as $revision) {
            if (!\in_array($revision->getId()->toRfc4122(), $selected, true) || !$this->circuit->canDecide($teacher, $revision->getCurrentStep())) {
                continue;
            }
            $decision === 'approve'
                ? $this->reviewer->approve($revision, $teacher, $result, $centre)
                : $this->reviewer->reject($revision, $teacher, $result, $centre);
            ++$count;
        }

        $count === 0
            ? $this->addFlash('error', $this->t('bulk_review.flash.none'))
            : $this->addFlash('success', $this->translator->trans('bulk_review.flash.' . $decision, ['%count%' => $count], 'activity_content'));

        return $this->redirectToActivity($activity);
    }

    /**
     * "Recordar a pendientes": one email to each teacher who still has something to do for the
     * activity (ActivityPendingOwnersFinder), listing just their own pending obligations in it. For
     * the centre's responsibility managers and whoever manages or reviews the activity's folder; at
     * most once an hour per activity (rate limiter "activity_reminder").
     */
    #[Route('/{activityId}/recordar-pendientes', name: 'app_activity_remind_pending', methods: ['POST'])]
    public function remindPending(string $activityId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $activity = $this->requireActivity($activityId, $centre);
        $sender   = $this->requireTeacher();
        if (!$this->canRemind($sender, $activity, $centre)) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid('activity_remind_pending_' . $activityId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        // From the tracking page the form can narrow the recipients and add a message; the button on
        // the activity card sends neither (everybody pending, no message). Ids not pending are ignored.
        $chosen  = $request->request->all('teachers');
        $message = mb_substr(trim($request->request->getString('message')), 0, self::MAX_REMINDER_MESSAGE);
        $back    = $request->request->getString('return') === 'tracking'
            ? $this->redirectToRoute('app_activity_tracking_detail', ['activityId' => $activityId])
            : $this->redirectToActivity($activity);

        // Nobody to write to without an address (e.g. an account created without one).
        $pending = array_values(array_filter(
            $this->pendingOwners->find($activity),
            static fn (array $p): bool => $p['teacher']->getEmail() !== null
                && ($chosen === [] || \in_array($p['teacher']->getId()->toRfc4122(), $chosen, true)),
        ));
        if ($pending === []) {
            $this->addFlash('success', $this->t('remind_pending.flash.nobody'));

            return $back;
        }

        if (!$this->activityReminderLimiter->create($activityId)->consume()->isAccepted()) {
            $this->addFlash('error', $this->t('remind_pending.flash.too_soon'));

            return $back;
        }

        $delivered = $this->reminderSender->send($activity, $pending, $sender, $message, $centre);
        if ($delivered > 0) {
            $this->addFlash('success', $this->translator->trans('remind_pending.flash.sent', ['%count%' => $delivered], 'activity_content'));
        }
        if ($delivered < \count($pending)) {
            $this->addFlash('error', $this->translator->trans('remind_pending.flash.not_delivered', ['%count%' => \count($pending) - $delivered], 'activity_content'));
        }

        return $back;
    }

    /** Same rule as ActivityBrowserComponent::canRemindPending(), which shows the button. */
    private function canRemind(Teacher $teacher, Activity $activity, EducationalCentre $centre): bool
    {
        $folder = $activity->getFolder();

        return $this->isGranted(EducationalCentreVoter::RESPONSIBILITIES, $centre)
            || ($folder !== null && ($this->access->canManageFolder($teacher, $folder) || $this->access->canReviewFolder($teacher, $folder)));
    }

    #[Route('', name: 'app_activities')]
    public function index(Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $canEdit      = $this->isGranted(EducationalCentreVoter::RESPONSIBILITIES, $centre);
        $requestedTab = $request->query->getString('tab');
        // A link carrying category/activity (the dashboard widget, the calendar, the notification
        // bell, search results…) always means "open this specific activity in the tree", so it
        // forces the "view" tab even without an explicit ?tab= — only a bare visit to /actividades
        // defaults to "mine", the personal at-a-glance list most teachers actually want first.
        $hasDeepLink  = $request->query->get('category') !== null || $request->query->get('activity') !== null;
        $tab          = match (true) {
            $requestedTab === 'view' => 'view',
            // The old "Editar categorías" tab, in saved links: categories are now edited in "Todas".
            $canEdit && $requestedTab === 'edit' => 'view',
            $requestedTab === 'mine' => 'mine',
            $hasDeepLink => 'view',
            default => 'mine',
        };

        return $this->render('activity/index.html.twig', [
            'centre' => $centre,
            'tab'    => $tab,
        ]);
    }

    /**
     * Uploads one or more submissions in a single step, one per dropzone row that had a file
     * staged when "Enviar entregas" was pressed (see assets/controllers/activity_submissions_controller.js).
     * Each file names its target row via a slot key (ActivitySubmissionSlot::key()); the expected
     * slots are recomputed server-side and every key is revalidated against them — never trusted
     * from the request — before anything is created.
     */
    #[Route('/{activityId}/entregas/subir', name: 'app_activity_submission_upload', methods: ['POST'])]
    public function uploadSubmissions(string $activityId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $activity = $this->requireActivity($activityId, $centre);
        $teacher  = $this->requireTeacher();
        $folder   = $activity->getFolder();
        if ($folder === null) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('activity_submission_upload_' . $activityId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        // Both files[N] and items[N][slotKey] use the SAME explicit N (see
        // _activity_submission_row.html.twig) rather than files[]/items[] — a plain files[]
        // gets renumbered by PHP to only the parts actually present in the request body, and
        // some browsers (mobile Safari included) omit untouched <input type="file"> entirely,
        // which would silently desync file N from the row it was really staged in.
        $uploadedFiles = $request->files->all('files');
        if ($uploadedFiles === []) {
            $this->addFlash('error', $this->t('upload.error.no_file'));

            return $this->backAfterUpload($request, $activity);
        }

        $problems = $this->uploadLimits->validate($uploadedFiles);
        if ($problems !== []) {
            $this->addFlash('error', implode(' ', $problems));

            return $this->backAfterUpload($request, $activity);
        }

        $slotsByKey = [];
        foreach ($this->slotBuilder->buildSlots($activity) as $slot) {
            $slotsByKey[$slot->key()] = $slot;
        }

        /** @var array<int, array{slotKey?: string}> $items */
        $items = $request->request->all('items');

        // Every file is checked before any is created: one the folder refuses turns the whole upload down, never half of it.
        $refused = $this->uploadLimits->firstRefusedByFolder($folder, $uploadedFiles);
        if ($refused !== null) {
            $this->addFlash('error', $this->translator->trans('upload.error.file_format_not_allowed', [
                '%filename%' => $refused,
            ], 'activity_content'));

            return $this->backAfterUpload($request, $activity);
        }

        $created        = 0;
        $blockedMessage = null;
        $anyLate        = false;
        /** @var array<string, true> $filledNow */
        $filledNow      = [];
        /** @var list<DocumentRevision> $pendingReview the deliveries that wait for a review, to tell whoever reviews them */
        $pendingReview  = [];
        foreach ($uploadedFiles as $i => $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                continue;
            }

            $slotKey = (string) ($items[$i]['slotKey'] ?? '');
            $slot    = $slotsByKey[$slotKey] ?? null;
            if ($slot === null) {
                continue;
            }

            // Each slot resolves its own window — a list-backed activity can have a leaf with its
            // own deadline override (see Activity::getDeadlineOverride()), open or closed
            // independently of the activity's own default window.
            $window = $this->windowChecker->for($activity, $teacher, $slot->deadlineItem($activity));
            if ($window->blocked) {
                $blockedMessage ??= $window->reason === ActivityWindowBlock::BeforeStart
                    ? 'submission.error.before_start'
                    : 'submission.error.after_end';

                continue;
            }

            if (!$this->responsibility->canFill($teacher, $activity, $slot)) {
                continue;
            }

            // Already covered — the UI shouldn't offer a dropzone for a filled slot, but revalidate defensively instead of creating a
            // duplicate. Nothing is flushed until the end, so a slot filled earlier in this same upload only shows in $filledNow.
            if (isset($filledNow[$slotKey]) || $this->slotBuilder->resolveSlot($activity, $slot) !== null) {
                continue;
            }
            $filledNow[$slotKey] = true;

            // resolveSlot() looks up an Individual-scope slot's document by its assigned
            // teacher ($slot->teacher), not by whoever is actually submitting — so a manager
            // uploading on someone else's behalf must still record that assigned teacher as the
            // uploader, or the document it creates would never match this slot again (it'd
            // permanently look unsubmitted here while sitting, orphaned, in the folder). For
            // ByProfile-scope slots $slot->teacher is always null, so this is just $teacher.
            $identity = $this->activitySlots->findOrCreate($activity, $slot, $this->slotBuilder->cycleKeyFor($activity, $slot));
            $document = $this->documentCreation->createWithFirstRevision($folder, $slot->displayName, $slot->profile, $slot->listItem, $file, $slot->teacher ?? $teacher, null, $identity);
            $pending  = $document->getPendingRevision();
            if ($pending !== null) {
                $pendingReview[] = $pending;
            }
            ++$created;
            $anyLate = $anyLate || $window->late;
        }

        if ($created === 0) {
            $this->addFlash('error', $this->t($blockedMessage ?? 'upload.error.no_file'));

            return $this->backAfterUpload($request, $activity);
        }

        $this->em->flush();
        $logData = ['activity' => $activity->getTitle(), 'count' => $created];
        if ($anyLate) {
            $logData['late'] = true;
        }
        $this->activityLogger->record('activity.submission_upload', $logData, $centre);
        $this->addFlash('success', $this->translator->trans('submission.flash.uploaded', ['%count%' => $created], 'activity_content'));

        // The same notice as an upload in the tree (FolderController::upload()): whoever reviews the folder hears of each delivery.
        foreach ($pendingReview as $revision) {
            $this->reviewNotifier->notifyReviewers($revision);
        }

        return $this->backAfterUpload($request, $activity);
    }

    /** Back to the list the upload started from ("return=dashboard" or "return=mine", the "Mis actividades" tab), else to the activity. */
    private function backAfterUpload(Request $request, Activity $activity): Response
    {
        return match ($request->request->getString('return')) {
            'dashboard' => $this->redirectToRoute('app_dashboard'),
            'mine'      => $this->redirectToRoute('app_activities', ['tab' => 'mine']),
            default     => $this->redirectToActivity($activity),
        };
    }

    private function requireActivity(string $activityId, EducationalCentre $centre): Activity
    {
        $activity = $this->activities->findByIdAndCentre($activityId, $centre) ?? throw $this->createNotFoundException();
        // A hidden activity doesn't exist for anyone but whoever can edit activities.
        if ($activity->isHidden() && !$this->isGranted(EducationalCentreVoter::RESPONSIBILITIES, $centre)) {
            throw $this->createNotFoundException();
        }

        return $activity;
    }

    private function requireTeacher(): Teacher
    {
        $user = $this->getUser();
        if (!$user instanceof Teacher) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function redirectToActivity(Activity $activity): Response
    {
        return $this->redirectToRoute('app_activities', [
            'category' => $activity->getCategory()->getId()->toRfc4122(),
            'activity' => $activity->getId()->toRfc4122(),
        ]);
    }

    private function translationDomain(): string
    {
        return 'activity_content';
    }
}
