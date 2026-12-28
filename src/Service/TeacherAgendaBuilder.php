<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ActivityDashboardItem;
use App\Model\ActivityObligationStatus;
use App\Model\AgendaEntry;
use App\Model\QualityTask;

/**
 * What a teacher has to do now — activities, "Mejora continua" tasks and documents to acknowledge as
 * read — in one list: overdue first, then what's due this week (or was sent back), then what has no
 * date, then the rest, each by due date. In separate blocks, a task overdue for weeks showed below an
 * activity due in two. Statuses come from ActivityObligationFinder and QualityTaskFinder, like everywhere else.
 */
final class TeacherAgendaBuilder
{
    /** An obligation due within this many days counts as "this week". */
    public const int WEEK_DAYS = 7;

    public function __construct(
        private readonly ActivityObligationFinder $obligations,
        private readonly QualityTaskFinder $qualityTasks,
        private readonly ReadAcknowledgementService $readAcknowledgements,
    ) {}

    /** @return list<AgendaEntry> most urgent first */
    public function build(Teacher $teacher, EducationalCentre $centre): array
    {
        $entries = [];
        foreach ($this->obligations->forTeacher($teacher, $centre) as $item) {
            if ($item->status->isActionable()) {
                $entries[] = new AgendaEntry($this->bucketOfActivity($item), $item->deadline, activity: $item);
            }
        }

        return self::sorted([...$entries, ...$this->besidesActivities($teacher, $centre)]);
    }

    /**
     * The part of the agenda that isn't an activity, which "Mis actividades" lists next to them.
     *
     * @return list<AgendaEntry> most urgent first
     */
    public function besidesActivities(Teacher $teacher, EducationalCentre $centre): array
    {
        $entries = [];
        foreach ($this->qualityTasks->forTeacher($teacher, $centre) as $task) {
            $entries[] = new AgendaEntry(
                match (true) {
                    $task->urgency === 'overdue' => AgendaEntry::OVERDUE,
                    $task->urgency === 'soon'    => AgendaEntry::WEEK,
                    $task->dueDate === null      => AgendaEntry::ANYTIME,
                    default                      => AgendaEntry::LATER,
                },
                $task->dueDate,
                task: $task,
            );
        }
        foreach ($this->readAcknowledgements->pendingFor($teacher, $centre) as $document) {
            $entries[] = new AgendaEntry(AgendaEntry::ANYTIME, null, reading: $document);
        }

        return self::sorted($entries);
    }

    /**
     * @param list<AgendaEntry> $entries
     *
     * @return list<AgendaEntry>
     */
    private static function sorted(array $entries): array
    {
        $rank = [AgendaEntry::OVERDUE => 0, AgendaEntry::WEEK => 1, AgendaEntry::ANYTIME => 2, AgendaEntry::LATER => 3];
        usort($entries, static fn (AgendaEntry $a, AgendaEntry $b): int => [$rank[$a->bucket], $a->dueDate ?? new \DateTimeImmutable('9999-12-31')]
            <=> [$rank[$b->bucket], $b->dueDate ?? new \DateTimeImmutable('9999-12-31')]);

        return $entries;
    }

    private function bucketOfActivity(ActivityDashboardItem $item): string
    {
        return match (true) {
            $item->status->isOverdue()                                                                  => AgendaEntry::OVERDUE,
            $item->status === ActivityObligationStatus::Rejected, $item->daysLeft <= self::WEEK_DAYS => AgendaEntry::WEEK,
            default                                                                                     => AgendaEntry::LATER,
        };
    }
}
