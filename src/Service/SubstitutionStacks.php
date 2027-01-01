<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Teacher;
use App\Entity\TeacherSubstitution;

/**
 * The substitutions going on, as one stack per post.
 *
 * The post belongs to its holder (`replaced`) and whoever arrived last does the job. If Ana falls ill and Nico replaces her, and then
 * Quim replaces Nico, Ana's post is [Nico, Quim]: both substitutions are of Ana, not one of the other. When someone comes back,
 * everyone who arrived after them leaves; when someone in the middle goes away, the others stay as they are.
 *
 * A teacher is being replaced if somebody is above them in any stack: in their own, or in that of whom they were replacing.
 */
final readonly class SubstitutionStacks
{
    /** @var array<string, non-empty-list<TeacherSubstitution>> by id (RFC 4122) of the holder, from the first to the last to arrive */
    private array $stacks;

    /** @param list<TeacherSubstitution> $substitutions */
    private function __construct(array $substitutions)
    {
        // The ids are UUID v7: sorting them is sorting by when they were registered.
        usort($substitutions, static fn (TeacherSubstitution $a, TeacherSubstitution $b): int => $a->getId()->toRfc4122() <=> $b->getId()->toRfc4122());
        $stacks = [];
        foreach ($substitutions as $substitution) {
            $stacks[self::idOf($substitution->getReplaced())][] = $substitution;
        }
        $this->stacks = $stacks;
    }

    /** @param list<TeacherSubstitution> $substitutions those of one centre: the ones already ended are left out */
    public static function open(array $substitutions): self
    {
        return new self(array_values(array_filter($substitutions, static fn (TeacherSubstitution $s): bool => $s->isOpen())));
    }

    /** @return list<TeacherSubstitution> those a teacher is doing, one for each post they occupy */
    public function by(Teacher $substitute): array
    {
        return array_values(array_filter(array_merge(...array_values($this->stacks)), static fn (TeacherSubstitution $s): bool => $s->getSubstitute() === $substitute));
    }

    /**
     * Those of whoever replaces a teacher directly, one for each post they occupied (empty: nobody replaces them).
     *
     * @return list<TeacherSubstitution>
     */
    public function over(Teacher $teacher): array
    {
        $result = [];
        foreach ($this->parts($teacher) as $above) {
            if ($above !== []) {
                $result[] = $above[0];
            }
        }

        return $result;
    }

    /**
     * All those that end if a teacher comes back: of whoever arrived after them at the posts they occupy.
     *
     * @return list<TeacherSubstitution>
     */
    public function above(Teacher $teacher): array
    {
        return array_merge(...$this->parts($teacher));
    }

    /** Whom it replaces directly: whoever was before in the stack or, if it is the first, the holder. */
    public function below(TeacherSubstitution $substitution): Teacher
    {
        $previous = $substitution->getReplaced();
        foreach ($this->stacks[self::idOf($previous)] ?? [] as $other) {
            if ($other === $substitution) {
                break;
            }
            $previous = $other->getSubstitute();
        }

        return $previous;
    }

    /** How many people are replacing another: whoever occupies several posts of the same teacher counts once, as in the list. */
    public function count(): int
    {
        $pairs = [];
        foreach ($this->stacks as $stack) {
            foreach ($stack as $substitution) {
                $pairs[self::idOf($this->below($substitution)) . '|' . self::idOf($substitution->getSubstitute())] = true;
            }
        }

        return \count($pairs);
    }

    /** @return non-empty-list<list<TeacherSubstitution>> for each post a teacher is in, those above them */
    private function parts(Teacher $teacher): array
    {
        $result = [$this->stacks[self::idOf($teacher)] ?? []];
        foreach ($this->stacks as $stack) {
            foreach ($stack as $i => $substitution) {
                if ($substitution->getSubstitute() === $teacher) {
                    $result[] = \array_slice($stack, $i + 1);
                }
            }
        }

        return $result;
    }

    private static function idOf(Teacher $teacher): string
    {
        return $teacher->getId()->toRfc4122();
    }
}
