<?php

declare(strict_types=1);

namespace App\Service\Approval;

use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Repository\TeacherRepository;
use App\Service\DocumentTreeAccessChecker;
use App\Service\LeafTeachers;
use App\Service\ProfileAssignmentRowBuilder;
use App\Service\Writing\WritingException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * «Revisado por»: the profiles whoever sends a document may ask to look at it before it goes on, as things stand now — those held by
 * somebody active, in the centre's current course, who can get to the folder and is not the sender.
 */
final class PriorReviewers implements ResetInterface
{
    /** What the picker sends for «Nadie». */
    public const string NONE = 'none';

    /** @var array<string, list<Teacher>> centre id => the teachers of its current course */
    private array $course = [];

    public function __construct(
        private readonly DocumentTreeAccessChecker $access,
        private readonly LeafTeachers $membership,
        private readonly TeacherRepository $teachers,
        private readonly ProfileAssignmentRowBuilder $rows,
    ) {}

    /**
     * What the picker lists. Nothing for the folder of an activity: its deliveries follow the circuit of the folder or of their model.
     *
     * @return list<ProfileAssignmentRow>
     */
    public function offered(Folder $folder, Teacher $sender): array
    {
        if ($folder->getActivity() !== null) {
            return [];
        }
        $centre   = $folder->getEducationalCentre();
        $eligible = array_filter($this->courseOf($centre), fn (Teacher $t): bool => !$t->getId()->equals($sender->getId())
            && $this->membership->isInCourse($t, $centre)
            && $this->access->canReachFolder($t, $folder));

        return $eligible === [] ? [] : array_values(array_filter(
            $this->rows->buildActiveRowsForPicker($centre),
            fn (ProfileAssignmentRow $row): bool => array_any($eligible, fn (Teacher $t): bool => $this->access->holdsProfile($t, $row->profile, $row->listItem)),
        ));
    }

    /**
     * The offered one with $key; null for `none`, which has to be said: an empty key is no answer.
     *
     * @throws WritingException `checker` when it cannot be asked
     */
    public function chosen(string $key, Folder $folder, Teacher $sender): ?ProfileAssignmentRow
    {
        if ($key === self::NONE) {
            return null;
        }

        return array_find($this->offered($folder, $sender), static fn (ProfileAssignmentRow $row): bool => $row->key() === $key)
            ?? throw new WritingException('checker');
    }

    /** Who was asked to look at $revision, as the picker calls it: `none`, or '' when it is gone. */
    public static function keyOf(?DocumentRevision $revision): string
    {
        $step = $revision?->getAddedStep();
        if ($step === null) {
            return self::NONE;
        }
        $asked   = $step->getLiveProfiles()[0] ?? null;
        $profile = $asked?->getSpecificProfile();

        return $asked === null || $profile === null ? '' : ProfileAssignmentRow::keyFor($profile, $asked->getListItem());
    }

    public function reset(): void
    {
        $this->course = [];
    }

    /** @return list<Teacher> with what each holds already loaded, in one query */
    private function courseOf(EducationalCentre $centre): array
    {
        return $this->course[$centre->getId()->toRfc4122()] ??= (function () use ($centre): array {
            $year     = $centre->getActiveAcademicYear();
            $teachers = $year === null ? [] : array_values($this->teachers->findByAcademicYearOrderedByName($year));
            $this->access->preloadHeld($centre, $teachers);

            return $teachers;
        })();
    }
}
