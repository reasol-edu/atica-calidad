<?php

declare(strict_types=1);

namespace App\Autocomplete;

use App\Entity\Teacher;
use App\Repository\AcademicYearRepository;
use App\Security\Voter\EducationalCentreVoter;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\Autocomplete\EntityAutocompleterInterface;

/**
 * @implements EntityAutocompleterInterface<Teacher>
 */
#[AutoconfigureTag('ux.entity_autocompleter', ['alias' => 'teacher_centre'])]
class TeacherCentreAutocompleter implements EntityAutocompleterInterface
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly AcademicYearRepository $academicYears,
    ) {}

    public function getEntityClass(): string
    {
        return Teacher::class;
    }

    public function createFilteredQueryBuilder(EntityRepository $repository, string $query): QueryBuilder
    {
        $qb = $repository->createQueryBuilder('t');

        if (trim($query) === '') {
            // The widget's own JS fires a request with an empty query as soon as it's focused,
            // before the configured minimum character count is reached. Matching nothing here
            // (rather than every teacher via LIKE '%%') keeps that pre-focus request from
            // silently pre-loading a full, unfiltered list that then just sits there getting
            // highlighted instead of actually narrowing down as the user types.
            return $qb->andWhere('1 = 0');
        }

        $academicYearId = trim(
            (string) ($this->requestStack->getCurrentRequest()?->query->getString('academicYearId') ?? '')
        );

        if ($academicYearId !== '') {
            $qb->join('t.academicYears', 'ay')
               ->where('ay.id = :yearId')
               ->setParameter('yearId', $academicYearId, 'uuid');
        }

        $q = '%' . $query . '%';

        return $qb
            ->andWhere(
                $qb->expr()->orX(
                    'UNACCENT(LOWER(t.name.firstName)) LIKE UNACCENT(LOWER(:q))',
                    'UNACCENT(LOWER(t.name.lastName)) LIKE UNACCENT(LOWER(:q))',
                    'UNACCENT(LOWER(t.username)) LIKE UNACCENT(LOWER(:q))',
                )
            )
            ->setParameter('q', $q)
            ->orderBy('t.name.lastName')
            ->addOrderBy('t.name.firstName');
    }

    public function getLabel(object $entity): string
    {
        return $entity->getName()->getLastName() . ', ' . $entity->getName()->getFirstName();
    }

    public function getValue(object $entity): mixed
    {
        return $entity->getId()->toRfc4122();
    }

    public function getAttributes(object $entity): array
    {
        return [];
    }

    public function isGranted(Security $security): bool
    {
        $academicYearId = trim(
            (string) ($this->requestStack->getCurrentRequest()?->query->getString('academicYearId') ?? '')
        );

        if ($academicYearId === '' || !Uuid::isValid($academicYearId)) {
            return $security->isGranted('ROLE_ADMIN');
        }

        $year = $this->academicYears->findById($academicYearId);
        if ($year === null) {
            return false;
        }

        return $security->isGranted(EducationalCentreVoter::RESPONSIBILITIES, $year->getEducationalCentre());
    }

    public function getGroupBy(): mixed
    {
        return null;
    }

    /** No groups, so no group labels to translate. */
    public function getTranslationDomain(): string|false|null
    {
        return false;
    }
}
