<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Document;

/**
 * One line of a teacher's agenda ("Tus próximos pasos"): an activity obligation, a "Mejora continua" task or a
 * document waiting to be acknowledged as read, placed in a bucket by how urgent it is — see TeacherAgendaBuilder.
 */
final readonly class AgendaEntry
{
    /** Past its deadline. */
    public const string OVERDUE = 'overdue';
    /** Due within a week, or sent back for another try. */
    public const string WEEK = 'week';
    /** Nothing says by when: a document to read, a report to classify. */
    public const string ANYTIME = 'anytime';

    /** Everything else that can be acted on now. */
    public const string LATER = 'later';

    public function __construct(
        public string $bucket,
        public ?\DateTimeImmutable $dueDate,
        public ?ActivityDashboardItem $activity = null,
        public ?QualityTask $task = null,
        public ?Document $reading = null,
    ) {}
}
