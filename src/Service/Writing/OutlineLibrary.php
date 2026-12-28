<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Entity\DocumentOutline;
use App\Entity\EducationalCentre;
use App\Model\SiblingOrder;
use App\Repository\DocumentOutlineRepository;
use App\Service\ActivityLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The outlines («guiones») of a centre, to start writing a document from: editing them, and loading the examples that come with the
 * application (config/quality/document_outlines.json). An outline has no images: they belong to a document.
 */
final class OutlineLibrary
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DocumentOutlineRepository $outlines,
        private readonly WrittenContent $content,
        private readonly ActivityLogger $logger,
        #[Autowire('%kernel.project_dir%/config/quality/document_outlines.json')]
        private readonly string $examplesPath,
    ) {}

    /**
     * Adds the example outlines the centre does not have yet (by name).
     *
     * @return int how many were added
     */
    public function loadExamples(EducationalCentre $centre): int
    {
        $data     = json_decode((string) file_get_contents($this->examplesPath), true, 16, \JSON_THROW_ON_ERROR);
        $examples = \is_array($data) && \is_array($data['outlines'] ?? null) ? $data['outlines'] : [];
        $existing = $this->outlines->findByCentre($centre);
        $names    = self::names($existing);
        $added    = 0;
        foreach ($examples as $example) {
            if (!\is_array($example) || !\is_string($example['name'] ?? null) || !\is_string($example['content'] ?? null) || isset($names[mb_strtolower($example['name'])])) {
                continue;
            }
            $outline = new DocumentOutline($centre, $example['name']);
            $outline->edit($example['name'], \is_string($example['description'] ?? null) ? $example['description'] : null, $this->content->clean($example['content']));
            $outline->setPosition(\count($existing) + $added);
            $this->em->persist($outline);
            ++$added;
        }
        $this->em->flush();
        $this->logger->record('document_outline.load_examples', ['count' => $added], $centre);

        return $added;
    }

    /** @throws WritingException `too_long` */
    public function save(DocumentOutline $outline, string $name, ?string $description, string $html): void
    {
        $outline->edit($name, $description, $this->content->clean($html));
        if (!$this->em->contains($outline)) {
            $outline->setPosition(\count($this->outlines->findByCentre($outline->getEducationalCentre())));
            $this->em->persist($outline);
        }
        $this->em->flush();
        $this->logger->record('document_outline.save', ['outline' => $outline->getName()], $outline->getEducationalCentre());
    }

    /** A copy with a number after its name, right after the original. */
    public function duplicate(DocumentOutline $outline): DocumentOutline
    {
        $centre = $outline->getEducationalCentre();
        $all    = $this->outlines->findByCentre($centre);
        $names  = self::names($all);
        $n      = 2;
        while (isset($names[mb_strtolower(self::numbered($outline->getName(), $n))])) {
            ++$n;
        }

        $copy = new DocumentOutline($centre, self::numbered($outline->getName(), $n));
        $copy->edit($copy->getName(), $outline->getDescription(), $outline->getContent())->setActive($outline->isActive());
        array_splice($all, (int) array_search($outline, $all, true) + 1, 0, [$copy]);
        foreach ($all as $position => $one) {
            $one->setPosition($position);
        }
        $this->em->persist($copy);
        $this->em->flush();
        $this->logger->record('document_outline.save', ['outline' => $copy->getName()], $centre);

        return $copy;
    }

    public function setActive(DocumentOutline $outline, bool $active): void
    {
        $outline->setActive($active);
        $this->em->flush();
        $this->logger->record('document_outline.save', ['outline' => $outline->getName()], $outline->getEducationalCentre());
    }

    /** @param int $direction -1 up, 1 down */
    public function move(DocumentOutline $outline, int $direction): void
    {
        SiblingOrder::move($this->outlines->findByCentre($outline->getEducationalCentre()), $outline, $direction);
        $this->em->flush();
    }

    public function delete(DocumentOutline $outline): void
    {
        $name   = $outline->getName();
        $centre = $outline->getEducationalCentre();
        $this->em->remove($outline);
        $this->em->flush();
        $this->logger->record('document_outline.delete', ['outline' => $name], $centre);
    }

    /**
     * @param list<DocumentOutline> $outlines
     *
     * @return array<string, true> their names in lower case
     */
    private static function names(array $outlines): array
    {
        $names = [];
        foreach ($outlines as $outline) {
            $names[mb_strtolower($outline->getName())] = true;
        }

        return $names;
    }

    private static function numbered(string $name, int $n): string
    {
        return mb_substr($name, 0, 245) . ' (' . $n . ')';
    }
}
