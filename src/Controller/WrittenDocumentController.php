<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\CurrentCentre;
use App\Entity\Document;
use App\Entity\DocumentDraft;
use App\Entity\DocumentRevisionCheck;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\Teacher;
use App\Repository\DocumentDraftRepository;
use App\Repository\DocumentOutlineRepository;
use App\Repository\DocumentRepository;
use App\Repository\DocumentRevisionCheckRepository;
use App\Repository\FolderRepository;
use App\Repository\WrittenImageRepository;
use App\Security\Voter\DocumentVoter;
use App\Service\AttachmentDownloadResponder;
use App\Service\DocumentTreeAccessChecker;
use App\Service\DocumentVersioning;
use App\Service\Writing\RevisionCheckers;
use App\Service\Writing\RevisionCheckService;
use App\Service\Writing\WrittenContent;
use App\Service\Writing\WrittenDocumentAccess;
use App\Service\Writing\WrittenDocumentService;
use App\Service\Writing\WrittenImages;
use App\Service\Writing\WritingException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writing a document in the application: starting it in a folder, the page where it is written (which saves it as it changes), its
 * images, the preview and publishing it. Who may is WrittenDocumentAccess's to say, on every route; a document of another centre, or
 * one the person may not edit, answers «not found», so nobody learns that somebody is writing it.
 */
#[Route('/arbol-documental')]
final class WrittenDocumentController extends AbstractController
{
    public function __construct(
        private readonly FolderRepository $folders,
        private readonly DocumentRepository $documents,
        private readonly DocumentDraftRepository $drafts,
        private readonly DocumentOutlineRepository $outlines,
        private readonly WrittenImageRepository $imageRepository,
        private readonly WrittenImages $images,
        private readonly WrittenDocumentService $service,
        private readonly WrittenDocumentAccess $writing,
        private readonly RevisionCheckService $checking,
        private readonly RevisionCheckers $checkers,
        private readonly DocumentRevisionCheckRepository $checks,
        private readonly DocumentTreeAccessChecker $access,
        private readonly DocumentVersioning $versioning,
        private readonly AttachmentDownloadResponder $downloads,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('/carpetas/{folderId}/redactar', name: 'app_document_tree_write_new', methods: ['GET', 'POST'])]
    public function new(string $folderId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $teacher = $this->teacher();
        $folder  = $this->folders->findByIdAndCentre($folderId, $centre) ?? throw $this->createNotFoundException();
        if (!$this->writing->canCreateIn($teacher, $folder)) {
            throw $this->createAccessDeniedException();
        }

        $outlines = $this->outlines->findByCentre($centre, onlyActive: true);
        // The same choice of profile as in an upload, in a folder organised by it.
        $rows  = $folder->isGroupByProfile() ? $this->access->allowedUploadProfileRows($teacher, $folder) : [];
        $name  = trim($request->request->getString('name'));
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('write_new_' . $folderId, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $chosen  = $request->request->getString('outline');
            $outline = $chosen === '' ? null : array_find($outlines, static fn ($o): bool => $o->getId()->toRfc4122() === $chosen);
            $row     = array_find($rows, static fn ($r): bool => $r->key() === $request->request->getString('profileKey'));
            $error   = match (true) {
                $name === ''                         => 'name_required',
                $chosen !== '' && $outline === null  => 'outline_gone',
                default                              => null,
            };
            if ($error === null) {
                $draft = $this->service->create($folder, $name, $request->request->getString('code'), $outline, $row?->profile, $row?->listItem, $teacher);

                return $this->redirectToEditor($draft->getDocument());
            }
        }

        return $this->render('writing/new.html.twig', [
            'centre'   => $centre,
            'folder'   => $folder,
            'outlines' => $outlines,
            'rows'     => $rows,
            'name'     => $name,
            'code'     => $request->request->getString('code'),
            'chosen'   => $request->request->getString('outline'),
            'profile'  => $request->request->getString('profileKey'),
            'error'    => $error,
        ], new Response(status: $error === null ? 200 : 422));
    }

    /** «Editar» in a document written here: opens its draft, starting one from the version in force when there is none. */
    #[Route('/redactar/{documentId}/editar', name: 'app_document_tree_write_edit', methods: ['POST'])]
    public function edit(string $documentId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $document = $this->documents->findByIdAndCentre($documentId, $centre) ?? throw $this->createNotFoundException();
        if (!$this->writing->canEdit($this->teacher(), $document, $this->drafts->findByDocument($document))) {
            throw $this->createNotFoundException();
        }
        $this->checkToken($request, 'write_edit_' . $documentId);
        try {
            $this->service->startEdit($document, $this->teacher());
        } catch (WritingException $e) {
            $this->addFlash('error', $e->trans($this->translator));

            return $this->redirectToFolder($document->getFolder(), $document);
        }

        return $this->redirectToEditor($document);
    }

    #[Route('/redactar/{documentId}', name: 'app_document_tree_write', methods: ['GET'])]
    public function write(string $documentId, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $draft    = $this->requireDraft($documentId, $centre);
        $document = $draft->getDocument();
        $folder   = $document->getFolder();

        return $this->render('writing/write.html.twig', [
            'centre'       => $centre,
            'draft'        => $draft,
            'document'     => $document,
            'folder'       => $folder,
            'returned'     => $draft->getSource()?->isRejected() === true ? $draft->getSource() : null,
            'inForce'      => $this->service->inForceInstead($draft)?->getRevision(),
            'unpublished'  => $document->getRevisions()->isEmpty(),
            'nextVersion'  => $this->service->nextVersion($document),
            'minVersion'   => $this->versioning->minimum($centre),
            // As in an upload: whoever manages the folder may say the number of the revision.
            'canNumber'    => $this->access->canManageFolder($this->teacher(), $folder),
            'offered'      => WrittenDocumentAccess::isOfferedIn($folder),
            'maxImage'     => $this->images->maxBytes(),
            'checkers'     => $this->checkers->offered($folder, $this->teacher()),
            'lastChecker'  => $this->lastChecker($document),
        ]);
    }

    /** Saves the draft: JSON { version, content, code, name }. Answers { version }, or 409 when somebody saved in between. */
    #[Route('/redactar/{documentId}/borrador', name: 'app_document_tree_write_save', methods: ['POST'])]
    public function save(string $documentId, Request $request, #[CurrentCentre] EducationalCentre $centre): JsonResponse
    {
        $draft = $this->requireDraft($documentId, $centre);
        if (!$this->isCsrfTokenValid('write_' . $documentId, $request->headers->get('X-CSRF-Token', ''))) {
            return new JsonResponse(['error' => 'csrf'], Response::HTTP_FORBIDDEN);
        }
        // JSON escapes some characters: a body much bigger than the longest text is refused before reading it.
        if (\strlen($request->getContent()) > 2 * WrittenContent::MAX_BYTES) {
            return $this->problem(new WritingException('too_long'), Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $payload = json_decode($request->getContent(), true);
        if (!\is_array($payload) || !\is_string($payload['content'] ?? null) || !\is_int($payload['version'] ?? null)) {
            return new JsonResponse(['error' => 'bad_request'], Response::HTTP_BAD_REQUEST);
        }
        $text = static fn (string $key): ?string => \is_string($payload[$key] ?? null) ? $payload[$key] : null;
        try {
            $this->service->save($draft, $payload['content'], $text('code'), $text('name'), $payload['version'], $this->teacher());
        } catch (WritingException $e) {
            return $this->problem($e, $e->reason === 'stale' ? Response::HTTP_CONFLICT : Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        return new JsonResponse(['version' => $draft->getVersion()]);
    }

    /** An image for the text (field `image`). Answers { id }. */
    #[Route('/redactar/{documentId}/imagenes', name: 'app_document_tree_write_image_add', methods: ['POST'])]
    public function addImage(string $documentId, Request $request, #[CurrentCentre] EducationalCentre $centre): JsonResponse
    {
        $draft = $this->requireDraft($documentId, $centre);
        if (!$this->isCsrfTokenValid('write_' . $documentId, $request->headers->get('X-CSRF-Token', ''))) {
            return new JsonResponse(['error' => 'csrf'], Response::HTTP_FORBIDDEN);
        }
        $file = $request->files->get('image');
        try {
            $image = $this->images->store($draft->getDocument(), $file instanceof UploadedFile ? $file : null);
        } catch (WritingException $e) {
            return $this->problem($e, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['id' => $image->getId()->toRfc4122()], Response::HTTP_CREATED);
    }

    /** An image of the text: for whoever may edit the draft, and — once a revision shows it — for whoever may open the document. */
    #[Route('/redactar/{documentId}/imagenes/{imageId}', name: 'app_document_tree_write_image', methods: ['GET'])]
    public function image(string $documentId, string $imageId, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $document = $this->documents->findByIdAndCentre($documentId, $centre);
        $image    = $document === null ? null : $this->imageRepository->findByIdAndDocument($imageId, $document);
        if ($document === null || $image === null) {
            throw $this->createNotFoundException();
        }
        $draft = $this->drafts->findByDocument($document);
        $edits = $draft !== null && $this->writing->canEdit($this->teacher(), $document, $draft);
        if (!$edits && !($this->isGranted(DocumentVoter::VIEW, $document) && $this->images->isPublished($image))) {
            throw $this->createNotFoundException();
        }

        $response = $this->downloads->respond($image->getFile()->getContent(), $image->getMimeType(), $image->getMimeType() === 'image/png' ? 'imagen.png' : 'imagen.jpg', true);
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        // What an id shows never changes; only this person's browser may keep it.
        $response->setPrivate()->setMaxAge(3600);

        return $response;
    }

    #[Route('/redactar/{documentId}/vista.pdf', name: 'app_document_tree_write_preview', methods: ['GET'])]
    public function preview(string $documentId, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $draft = $this->requireDraft($documentId, $centre);

        return $this->downloads->respond($this->service->preview($draft, $this->teacher()), 'application/pdf', $draft->getDocument()->getName() . '.pdf', true);
    }

    #[Route('/redactar/{documentId}/publicar', name: 'app_document_tree_write_publish', methods: ['POST'])]
    public function publish(string $documentId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $draft    = $this->requireDraft($documentId, $centre);
        $document = $draft->getDocument();
        $this->checkToken($request, 'write_publish_' . $documentId);

        try {
            $description = trim($request->request->getString('description'));
            $revision    = $this->service->publish(
                $draft,
                $request->request->getInt('draftVersion'),
                $description === '' ? null : mb_substr($description, 0, 2000),
                $this->teacher(),
                $this->chosenVersion($request, $document, $centre),
                $this->checkers->chosen($request->request->getString('checker', RevisionCheckers::NONE), $document->getFolder(), $this->teacher()),
            );
        } catch (WritingException $e) {
            $this->addFlash('error', $e->trans($this->translator));

            return $this->redirectToEditor($document);
        }
        $this->addFlash('success', $this->translator->trans($revision->isPendingReview() ? 'flash.sent' : 'flash.published', ['%version%' => $revision->getVersion()], 'writing'));

        return $this->redirectToFolder($document->getFolder(), $document);
    }

    /** «Revisado por»: changes the profile that has to check the version that is waiting, or takes it away. */
    #[Route('/redactar/{documentId}/revisor', name: 'app_document_tree_write_checker', methods: ['GET', 'POST'])]
    public function checker(string $documentId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $document = $this->documents->findByIdAndCentre($documentId, $centre);
        $check    = $document === null ? null : array_find($this->checks->findByDocuments([$document]), static fn (DocumentRevisionCheck $c): bool => $c->isOpen());
        if ($document === null || $check === null || !$this->checking->canChange($this->teacher(), $check)) {
            throw $this->createNotFoundException();
        }
        $folder = $document->getFolder();
        $sender = $check->getRevision()->getUploadedBy();
        if ($request->isMethod('POST')) {
            $this->checkToken($request, 'write_checker_' . $documentId);
            try {
                $this->checking->change($check, $this->checkers->chosen($request->request->getString('checker'), $folder, $sender));
                $this->addFlash('success', $this->translator->trans('flash.checker', [], 'writing'));
            } catch (WritingException $e) {
                $this->addFlash('error', $e->trans($this->translator));
            }

            return $this->redirectToFolder($folder, $document);
        }

        return $this->render('writing/checker.html.twig', [
            'centre'   => $centre,
            'document' => $document,
            'folder'   => $folder,
            'check'    => $check,
            'checkers' => $this->checkers->offered($folder, $sender),
            'selected' => RevisionCheckers::keyOf($check),
        ]);
    }

    /** The profile that was asked to check the latest version, as the picker calls it (`none`, or '' when it is gone): the one proposed for the next. */
    private function lastChecker(Document $document): string
    {
        $latest = null;
        foreach ($document->getRevisions() as $revision) {
            $latest = $latest === null || $revision->getVersion() > $latest->getVersion() ? $revision : $latest;
        }
        $check = $latest === null ? null : $this->checks->findByRevision($latest);

        return $check === null ? RevisionCheckers::NONE : RevisionCheckers::keyOf($check);
    }

    /** Starts the draft again from the version in force, instead of the one that was sent back. */
    #[Route('/redactar/{documentId}/desde-la-vigente', name: 'app_document_tree_write_restart', methods: ['POST'])]
    public function restart(string $documentId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $draft = $this->requireDraft($documentId, $centre);
        $this->checkToken($request, 'write_restart_' . $documentId);
        try {
            $this->service->restartFromInForce($draft, $this->teacher());
            $this->addFlash('success', $this->translator->trans('flash.restarted', ['%version%' => $draft->getSource()?->getVersion()], 'writing'));
        } catch (WritingException $e) {
            $this->addFlash('error', $e->trans($this->translator));
        }

        return $this->redirectToEditor($draft->getDocument());
    }

    #[Route('/redactar/{documentId}/descartar', name: 'app_document_tree_write_discard', methods: ['POST'])]
    public function discard(string $documentId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $draft       = $this->requireDraft($documentId, $centre);
        $document    = $draft->getDocument();
        $unpublished = $document->getRevisions()->isEmpty();
        $this->checkToken($request, 'write_discard_' . $documentId);

        $this->service->discard($draft, $this->teacher());
        $this->addFlash('success', $this->translator->trans($unpublished ? 'flash.trashed' : 'flash.discarded', [], 'writing'));

        return $this->redirectToFolder($document->getFolder(), $unpublished ? null : $document);
    }

    /**
     * The number typed for the revision, only from whoever manages the folder (as in FolderController::uploadRevision()); null for the next one.
     *
     * @throws WritingException `version_invalid`, `version_in_use`
     */
    private function chosenVersion(Request $request, Document $document, EducationalCentre $centre): ?int
    {
        $typed = trim($request->request->getString('version'));
        if ($typed === '' || !$this->access->canManageFolder($this->teacher(), $document->getFolder())) {
            return null;
        }
        $minimum = $this->versioning->minimum($centre);
        if (preg_match('/^\d{1,6}$/', $typed) !== 1 || (int) $typed < $minimum) {
            throw new WritingException('version_invalid', ['%min%' => $minimum]);
        }
        if ($document->hasVersion((int) $typed)) {
            throw new WritingException('version_in_use', ['%version%' => (int) $typed]);
        }

        return (int) $typed;
    }

    private function requireDraft(string $documentId, EducationalCentre $centre): DocumentDraft
    {
        $document = $this->documents->findByIdAndCentre($documentId, $centre);
        $draft    = $document === null ? null : $this->drafts->findByDocument($document);
        if ($document === null || $draft === null || !$this->writing->canEdit($this->teacher(), $document, $draft)) {
            throw $this->createNotFoundException();
        }

        return $draft;
    }

    private function problem(WritingException $e, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $e->reason, 'message' => $e->trans($this->translator)], $status);
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    private function redirectToEditor(Document $document): Response
    {
        return $this->redirectToRoute('app_document_tree_write', ['documentId' => $document->getId()->toRfc4122()]);
    }

    private function redirectToFolder(Folder $folder, ?Document $highlight): Response
    {
        return $this->redirectToRoute('app_document_tree', [
            'section' => $folder->getDocumentSection()->getId()->toRfc4122(),
            'folder'  => $folder->getId()->toRfc4122(),
        ] + ($highlight === null ? [] : ['highlight' => $highlight->getId()->toRfc4122()]));
    }

    private function teacher(): Teacher
    {
        $user = $this->getUser();

        return $user instanceof Teacher ? $user : throw $this->createAccessDeniedException();
    }
}
