<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Entity\Document;
use App\Entity\WrittenImage;
use App\Repository\DocumentDraftRepository;
use App\Repository\WrittenImageRepository;
use App\Repository\WrittenRevisionRepository;
use App\Service\DocumentCreationService;
use App\Service\DocumentFileGarbageCollector;
use App\Service\UploadLimits;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** The images of the documents written in the application: storing one, reading them for the PDF and dropping the ones no text shows. */
final class WrittenImages
{
    /** What one image may weigh, what all of a document's may, and how many dots a side may have (the PDF library loads them whole). */
    public const int MAX_BYTES       = 5 * 1024 * 1024;
    public const int MAX_TOTAL_BYTES = 30 * 1024 * 1024;
    public const int MAX_SIDE        = 5000;

    /** The EXIF orientations a phone gives a photo, and how many degrees (anticlockwise) put it upright. */
    private const array ROTATIONS = [3 => 180, 6 => 270, 8 => 90];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WrittenImageRepository $images,
        private readonly DocumentDraftRepository $drafts,
        private readonly WrittenRevisionRepository $revisions,
        private readonly DocumentCreationService $files,
        private readonly DocumentFileGarbageCollector $garbageCollector,
        private readonly UploadLimits $limits,
    ) {}

    /**
     * Stores an image for the text of $document; the text does not change here, the page puts it in and saves.
     *
     * @throws WritingException `image_upload`, `image_too_large`, `image_type`, `image_total`
     */
    public function store(Document $document, ?UploadedFile $file): WrittenImage
    {
        if ($file === null || !$file->isValid()) {
            $tooLarge = \in_array($file?->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true);
            throw $tooLarge ? $this->tooLarge() : new WritingException('image_upload');
        }
        if ((int) $file->getSize() > $this->maxBytes()) {
            throw $this->tooLarge();
        }

        $content = (string) file_get_contents($file->getPathname());
        // What it is, by its content: neither its name nor what the browser says count.
        $info = @getimagesizefromstring($content);
        if ($info === false || !\in_array($info['mime'], ['image/png', 'image/jpeg'], true)) {
            throw new WritingException('image_type');
        }
        if (max($info[0], $info[1]) > self::MAX_SIDE) {
            throw new WritingException('image_side', ['%max%' => self::MAX_SIDE]);
        }
        if ($this->images->totalBytes($document) + \strlen($content) > self::MAX_TOTAL_BYTES) {
            throw new WritingException('image_total', ['%max%' => $this->limits->formatSize(self::MAX_TOTAL_BYTES)]);
        }

        $content = $info['mime'] === 'image/jpeg' ? self::upright($content) : $content;
        $image   = new WrittenImage($document, $this->files->storeFile($content, $info['mime'], $info['mime'] === 'image/png' ? 'imagen.png' : 'imagen.jpg'), $info['mime']);
        $this->em->persist($image);
        $this->em->flush();

        return $image;
    }

    public function maxBytes(): int
    {
        return min(self::MAX_BYTES, $this->limits->maxFileBytes());
    }

    /** @return list<string> the ids of the images of $document, the ones its text may point at */
    public function idsOf(Document $document): array
    {
        return array_keys($this->images->findByDocument($document));
    }

    /**
     * The images $html shows, with their content.
     *
     * @return array<string, array{mime: string, content: string}>
     */
    public function contentsFor(Document $document, string $html): array
    {
        $own = $this->images->findByDocument($document);
        $out = [];
        foreach (WrittenContent::imageIds($html) as $id) {
            if (isset($own[$id])) {
                $out[$id] = ['mime' => $own[$id]->getMimeType(), 'content' => $own[$id]->getFile()->getContent()];
            }
        }

        return $out;
    }

    /** Whether any published revision shows the image: who sees the document may see it then, and not when it is only in a draft. */
    public function isPublished(WrittenImage $image): bool
    {
        foreach ($this->revisions->findByDocument($image->getDocument()) as $revision) {
            if (\in_array($image->getId()->toRfc4122(), WrittenContent::imageIds($revision->getContent()), true)) {
                return true;
            }
        }

        return false;
    }

    /** Deletes the images neither the draft nor any revision shows: when a draft is published or discarded, not while somebody may undo. */
    public function prune(Document $document): void
    {
        $used  = WrittenContent::imageIds($this->drafts->findByDocument($document)?->getContent() ?? '');
        foreach ($this->revisions->findByDocument($document) as $revision) {
            $used = [...$used, ...WrittenContent::imageIds($revision->getContent())];
        }

        $files = [];
        foreach ($this->images->findByDocument($document) as $id => $image) {
            if (!\in_array($id, $used, true)) {
                $files[] = $image->getFile();
                $this->em->remove($image);
            }
        }
        $this->em->flush();
        foreach ($files as $file) {
            $this->garbageCollector->deleteIfOrphaned($file);
        }
    }

    private function tooLarge(): WritingException
    {
        return new WritingException('image_too_large', ['%max%' => $this->limits->formatSize($this->maxBytes())]);
    }

    /** A photo of a phone is stored lying down with a note to turn it, which browsers follow and the PDF library does not. */
    private static function upright(string $jpeg): string
    {
        if (!\function_exists('exif_read_data')) {
            return $jpeg;
        }
        $exif    = @exif_read_data('data://image/jpeg;base64,' . base64_encode($jpeg));
        $degrees = self::ROTATIONS[\is_array($exif) && \is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1] ?? null;
        if ($degrees === null) {
            return $jpeg;
        }
        $picture = @imagecreatefromstring($jpeg);
        $turned  = $picture === false ? false : imagerotate($picture, $degrees, 0);
        if ($turned === false) {
            return $jpeg;
        }
        ob_start();
        imagejpeg($turned, null, 90);

        return (string) ob_get_clean() ?: $jpeg;
    }
}
