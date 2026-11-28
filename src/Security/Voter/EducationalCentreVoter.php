<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, EducationalCentre>
 */
final class EducationalCentreVoter extends Voter
{
    /** Access to the educational centre management section. Subject: EducationalCentre */
    public const SECTION = 'educational_centre.section';

    /**
     * Access to the Responsibilities section (specific profiles, lists).
     * Broader than SECTION: also granted to the centre's quality managers,
     * not just its admins. Subject: EducationalCentre
     */
    public const RESPONSIBILITIES = 'educational_centre.responsibilities';

    /**
     * Access to the Informes section (document master list, document reviews, activity status).
     * Granted to whoever answers for the quality system as a whole: the centre's admins, its
     * quality managers and its internal auditors — who can already see every document anyway.
     * Subject: EducationalCentre
     */
    public const REPORTS = 'educational_centre.reports';

    /**
     * Working in the centre at all: the same rule as picking it (EducationalCentreRepository::isAccessibleByTeacher()). For the
     * live components whose centre travels in their props instead of coming from the session, which TenantContext re-checks on every
     * request by itself. Subject: EducationalCentre
     */
    public const MEMBER = 'educational_centre.member';

    public function __construct(private readonly EducationalCentreRepository $centres) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::SECTION, self::RESPONSIBILITIES, self::REPORTS, self::MEMBER], true) && $subject instanceof EducationalCentre;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof Teacher) {
            return false;
        }

        /** @var EducationalCentre $subject */
        if ($user->isAdmin() || self::isIn($subject->getAdmins(), $user)) {
            return true;
        }

        return match ($attribute) {
            self::MEMBER           => $this->centres->isAccessibleByTeacher($subject, $user),
            self::RESPONSIBILITIES => self::isIn($subject->getQualityManagers(), $user),
            self::REPORTS          => self::isIn($subject->getQualityManagers(), $user) || self::isIn($subject->getInternalAuditors(), $user),
            default                => false,
        };
    }

    /**
     * Whether $teacher is one of $teachers — by who they are (the user identifier, the unique username), not by object: the user of the
     * session and the one a collection holds can be two instances of the same teacher (loaded by different managers, or before and
     * after a clear()), and contains() would say no.
     *
     * @param iterable<Teacher> $teachers
     */
    private static function isIn(iterable $teachers, Teacher $teacher): bool
    {
        foreach ($teachers as $candidate) {
            if ($candidate === $teacher || $candidate->getUserIdentifier() === $teacher->getUserIdentifier()) {
                return true;
            }
        }

        return false;
    }
}
