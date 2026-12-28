<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\Document;
use App\Entity\Teacher;
use App\Model\ActivityDashboardItem;
use App\Model\ActivityObligationStatus;
use App\Model\PendingReviewGroup;
use App\Model\QualityTask;
use App\Service\ActivityObligationFinder;
use App\Service\PendingReviewFinder;
use App\Service\QualityTaskFinder;
use App\Service\ReadAcknowledgementService;
use App\Service\TenantContextInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Header bell: a live-computed queue of things the current teacher needs to act on in the
 * selected centre — no persisted notification, no read/unread state. An item drops out of the
 * queue the moment its underlying condition is resolved (activity completed, revision reviewed,
 * "Mejora continua" task done — see QualityTaskFinder).
 */
#[AsLiveComponent]
class NotificationBellComponent extends AbstractController
{
    use DefaultActionTrait;

    private const int MAX_ITEMS = 8;

    /** @var list<array{type: 'activity'|'review'|'quality'|'reading', entity: ActivityDashboardItem|PendingReviewGroup|QualityTask|Document, date: \DateTimeImmutable}>|null */
    private ?array $items = null;

    private int $total = 0;

    private int $urgent = 0;

    public function __construct(
        private readonly TenantContextInterface $tenant,
        private readonly ActivityObligationFinder $obligations,
        private readonly PendingReviewFinder $pendingReview,
        private readonly QualityTaskFinder $qualityTasks,
        private readonly ReadAcknowledgementService $readAcknowledgements,
    ) {}

    /** @return list<array{type: 'activity'|'review'|'quality'|'reading', entity: ActivityDashboardItem|PendingReviewGroup|QualityTask|Document, date: \DateTimeImmutable}> */
    public function getVisibleItems(): array
    {
        $this->load();

        return array_slice($this->items ?? [], 0, self::MAX_ITEMS);
    }

    public function getTotal(): int
    {
        $this->load();

        return $this->total;
    }

    /**
     * How many of getTotal() ask for attention now — the number on the bell. Everything pending
     * used to be counted, so the badge hardly ever dropped and stopped meaning anything. Urgent is:
     * an activity already past its deadline (or late, or rejected) or due within a week; a
     * "Mejora continua" task overdue or due within a week (QualityTask::$urgency); and every
     * submission waiting for this teacher's review, which is somebody else's work held up.
     */
    public function getUrgentCount(): int
    {
        $this->load();

        return $this->urgent;
    }

    /**
     * Split out of getVisibleItems() so the dropdown can group activities and pending reviews
     * under their own heading instead of a single interleaved list — the two are different kinds
     * of "thing to do" (finish something yourself vs. review someone else's submission) and
     * sharing one flat list made them hard to tell apart at a glance.
     *
     * @return list<array{type: 'activity', entity: ActivityDashboardItem, date: \DateTimeImmutable}>
     */
    public function getVisibleActivityItems(): array
    {
        $activities = [];
        foreach ($this->getVisibleItems() as $item) {
            if ($item['entity'] instanceof ActivityDashboardItem) {
                $activities[] = ['type' => 'activity', 'entity' => $item['entity'], 'date' => $item['date']];
            }
        }

        return $activities;
    }

    /** @return list<array{type: 'review', entity: PendingReviewGroup, date: \DateTimeImmutable}> */
    public function getVisibleReviewItems(): array
    {
        $reviews = [];
        foreach ($this->getVisibleItems() as $item) {
            if ($item['entity'] instanceof PendingReviewGroup) {
                $reviews[] = ['type' => 'review', 'entity' => $item['entity'], 'date' => $item['date']];
            }
        }

        return $reviews;
    }

    /** @return list<QualityTask> "Mejora continua": what to classify, analyse, do or verify */
    public function getVisibleQualityItems(): array
    {
        $tasks = [];
        foreach ($this->getVisibleItems() as $item) {
            if ($item['entity'] instanceof QualityTask) {
                $tasks[] = $item['entity'];
            }
        }

        return $tasks;
    }

    /** @return list<Document> what they have to read and confirm */
    public function getVisibleReadingItems(): array
    {
        $documents = [];
        foreach ($this->getVisibleItems() as $item) {
            if ($item['entity'] instanceof Document) {
                $documents[] = $item['entity'];
            }
        }

        return $documents;
    }

    private function load(): void
    {
        if ($this->items !== null) {
            return;
        }

        $centre = $this->tenant->getSelectedCentre();
        $user   = $this->getUser();
        if ($centre === null || !$user instanceof Teacher) {
            $this->items = [];

            return;
        }

        // Only what the teacher can act on right now — not what waits for someone else's approval,
        // hasn't opened yet or is closed (see ActivityObligationStatus::isActionable()).
        $activities = array_values(array_filter(
            $this->obligations->forTeacher($user, $centre),
            static fn (ActivityDashboardItem $i): bool => $i->status->isActionable(),
        ));
        $reviews = $this->pendingReview->forTeacher($user, $centre);
        $quality = $this->qualityTasks->forTeacher($user, $centre);
        $reading = $this->readAcknowledgements->pendingFor($user, $centre);

        $this->total  = count($activities) + count($reviews) + count($quality) + count($reading);
        $this->urgent = count(array_filter($activities, static fn (ActivityDashboardItem $i): bool => match ($i->status) {
            ActivityObligationStatus::Overdue, ActivityObligationStatus::Late, ActivityObligationStatus::Rejected => true,
            ActivityObligationStatus::Open => $i->daysLeft <= QualityTask::SOON_DAYS,
            default => false,
        })) + count($reviews) + count(array_filter($quality, static fn (QualityTask $t): bool => $t->urgency === 'overdue' || $t->urgency === 'soon'));

        $items = [];
        foreach ($activities as $item) {
            $items[] = ['type' => 'activity', 'entity' => $item, 'date' => $item->deadline];
        }
        // An activity's submissions awaiting review come as one line, not one per submission.
        foreach ($this->pendingReview->group($reviews) as $group) {
            $items[] = ['type' => 'review', 'entity' => $group, 'date' => $group->oldestAt()];
        }
        // Classifying has no due date: it goes by when it was reported.
        foreach ($quality as $task) {
            $items[] = ['type' => 'quality', 'entity' => $task, 'date' => $task->dueDate ?? $task->finding?->getReportedAt() ?? $task->action?->getCreatedAt() ?? new \DateTimeImmutable()];
        }
        // Reading has no due date either: it goes by the version to read.
        foreach ($reading as $document) {
            $items[] = ['type' => 'reading', 'entity' => $document, 'date' => $document->getActiveRevision()?->getRevisedAt() ?? new \DateTimeImmutable()];
        }

        usort($items, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        $this->items = $items;
    }
}
