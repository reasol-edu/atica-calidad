<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Entity\DocumentRevisionCheck;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Repository\TeacherRepository;
use App\Service\DocumentTreeAccessChecker;
use App\Service\LeafTeachers;
use App\Service\ProfileAssignmentRowBuilder;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who can check a revision («Revisado por»), and which profiles can be asked to: always as things stand now. A person counts when they
 * hold the profile (DocumentTreeAccessChecker, the same rule as a folder's permissions), are active and in the centre's current course,
 * can get to the folder, and did not send the revision themselves.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class RevisionCheckers implements ResetInterface
{
    /** What a check that still waits needs: somebody to answer, another profile because this one has nobody, or because it is gone. */
    public const string WAITING = 'waiting';
    public const string NOBODY  = 'nobody';
    public const string LOST    = 'lost';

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
     * The profiles, and nodes of their lists, that somebody could check something of $folder sent by $sender with: what the picker lists.
     *
     * @return list<ProfileAssignmentRow>
     */
    public function offered(Folder $folder, Teacher $sender): array
    {
        $centre   = $folder->getEducationalCentre();
        $eligible = array_filter($this->courseOf($centre), fn (Teacher $t): bool => $this->isEligible($t, $folder, $sender));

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

    /** What the picker calls the profile of $check; '' when it is gone. */
    public static function keyOf(DocumentRevisionCheck $check): string
    {
        $profile = $check->getProfile();

        return $profile === null || $check->isLost() ? '' : ProfileAssignmentRow::keyFor($profile, $check->getListItem());
    }

    /** @return list<Teacher> who can answer $check */
    public function people(DocumentRevisionCheck $check): array
    {
        return array_values(array_filter($this->courseOf($this->folderOf($check)->getEducationalCentre()), fn (Teacher $t): bool => $this->includes($check, $t)));
    }

    /** Whether $teacher is one of the people of $check, answered or not. */
    public function includes(DocumentRevisionCheck $check, Teacher $teacher): bool
    {
        $profile = $check->getProfile();

        return $profile !== null && !$check->isLost()
            && $this->access->holdsProfile($teacher, $profile, $check->getListItem())
            && $this->isEligible($teacher, $this->folderOf($check), $check->getRevision()->getUploadedBy());
    }

    /** @return self::WAITING|self::NOBODY|self::LOST */
    public function stateOf(DocumentRevisionCheck $check): string
    {
        if ($check->isLost()) {
            return self::LOST;
        }

        return array_any($this->courseOf($this->folderOf($check)->getEducationalCentre()), fn (Teacher $t): bool => $this->includes($check, $t)) ? self::WAITING : self::NOBODY;
    }

    public function postFlush(): void
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->course = [];
    }

    private function isEligible(Teacher $teacher, Folder $folder, Teacher $sender): bool
    {
        return !$teacher->getId()->equals($sender->getId())
            && $this->membership->isInCourse($teacher, $folder->getEducationalCentre())
            && $this->access->canReachFolder($teacher, $folder);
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

    private function folderOf(DocumentRevisionCheck $check): Folder
    {
        return $check->getRevision()->getDocument()->getFolder();
    }
}
