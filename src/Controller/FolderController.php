<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\CurrentCentre;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Repository\DocumentDraftRepository;
use App\Repository\DocumentRepository;
use App\Service\Approval\PriorReviewers;
use App\Repository\DocumentRevisionRepository;
use App\Repository\FolderRepository;
use App\Repository\FormModelRepository;
use App\Security\Voter\DocumentVoter;
use App\Security\Voter\FolderVoter;
use App\Security\Voter\QualityVoter;
use App\Service\ActivityLogger;
use App\Service\ActivitySubmissionFilenameBuilder;
use App\Service\AttachmentDownloadResponder;
use App\Service\DocumentCreationService;
use App\Service\DocumentReviewNotifier;
use App\Service\DocumentRevisionReviewer;
use App\Service\DocumentTreeAccessChecker;
use App\Service\DocumentVersioning;
use App\Service\FolderZipExporter;
use App\Service\UploadLimits;
use App\Service\Writing\WritingException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Uploading, downloading and reviewing a folder's documents — always a plain multipart POST
 * controller (see ListItemController::import()/DocumentTreeController::import() for the same
 * convention), never a LiveAction: Symfony UX Live Components in this app never handle file
 * uploads directly. Renaming, deleting, moving, reordering documents and picking a document's
 * active revision are plain state changes and live as LiveActions on SectionBrowserComponent
 * instead.
 */
#[Route('/arbol-documental/carpetas/{folderId}')]
class FolderController extends AbstractController
{
    use TranslatorTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly FolderRepository $folders,
        private readonly DocumentRepository $documents,
        private readonly DocumentRevisionRepository $revisions,
        private readonly DocumentTreeAccessChecker $access,
        private readonly AttachmentDownloadResponder $downloadResponder,
        private readonly DocumentCreationService $documentCreation,
        private readonly DocumentReviewNotifier $reviewNotifier,
        private readonly DocumentRevisionReviewer $reviewer,
        private readonly FolderZipExporter $folderZipExporter,
        private readonly ActivityLogger $activityLogger,
        private readonly ActivitySubmissionFilenameBuilder $submissionFilename,
        private readonly UploadLimits $uploadLimits,
        private readonly DocumentVersioning $versioning,
        private readonly DocumentDraftRepository $drafts,
        private readonly PriorReviewers $priorReviewers,
        private readonly FormModelRepository $formModels,
    ) {}

    /**
     * Uploads one or more new documents in a single step: the dropzone already collects, per file,
     * the document name/initial version/upload profile client-side (see
     * assets/controllers/file_drop_controller.js), submitted alongside the files themselves — no
     * separate confirmation screen or server-side upload batch.
     */
    #[Route('/subir', name: 'app_folder_upload', methods: ['POST'])]
    public function upload(string $folderId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $folder  = $this->requireFolder($folderId, $centre);
        $teacher = $this->requireTeacher();
        $this->denyAccessUnlessGranted(FolderVoter::UPLOAD, $folder);
        // An activity's folder takes its deliveries through the activity (ActivityController::uploadSubmissions(), which records the
        // slot each one is for): the tree shows a link there, not a dropzone, and a hand-made request may not go round it.
        if ($folder->getActivity() !== null) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid('folder_upload_' . $folderId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $uploadedFiles = $request->files->all('files');
        if ($uploadedFiles === []) {
            $this->addFlash('error', $this->t('upload.error.no_file'));

            return $this->redirectToFolder($folder, $request);
        }

        $problems = $this->uploadLimits->validate($uploadedFiles);
        if ($problems !== []) {
            $this->addFlash('error', implode(' ', $problems));

            return $this->redirectToFolder($folder, $request);
        }

        // Every file is checked before any is created: one the folder refuses turns the whole upload down, never half of it.
        $refused = $this->uploadLimits->firstRefusedByFolder($folder, $uploadedFiles);
        if ($refused !== null) {
            $this->addFlash('error', $this->translator->trans('upload.error.file_format_not_allowed', [
                '%filename%' => $refused,
            ], 'document_content'));

            return $this->redirectToFolder($folder, $request);
        }

        $allowedProfileRows = $this->access->allowedUploadProfileRows($teacher, $folder);
        $requiresProfile    = $folder->isGroupByProfile();
        /** @var array<int, array{version?: string, profileKey?: string}> $items */
        $items = $request->request->all('items');

        $created           = 0;
        $pendingReviewDocs = [];
        $reviewer = $this->chosenReviewer($request, $folder, $teacher);
        if ($reviewer === false) {
            return $this->redirectToFolder($folder, $request);
        }

        foreach ($uploadedFiles as $i => $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                continue;
            }

            $item   = $items[$i] ?? [];
            $name    = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            // The starting version typed in the dropzone, never below what the centre allows (a blank or odd value becomes that minimum).
            $minimum = $this->versioning->minimum($centre);
            $typed   = trim((string) ($item['version'] ?? ''));
            $version = $typed !== '' && is_numeric($typed) ? max($minimum, (int) $typed) : $minimum;

            $profileKey = (string) ($item['profileKey'] ?? '');
            $profile    = null;
            $listItem   = null;
            if ($requiresProfile && $profileKey !== '') {
                foreach ($allowedProfileRows as $row) {
                    if ($row->key() === $profileKey) {
                        $profile  = $row->profile;
                        $listItem = $row->listItem;

                        break;
                    }
                }
            }

            $document = $this->documentCreation->createWithFirstRevision($folder, $name, $profile, $listItem, $file, $teacher, $version, reviewer: $reviewer);
            if ($document->isPendingApproval()) {
                $pendingReviewDocs[] = $document;
            }

            ++$created;
        }

        if ($created === 0) {
            $this->addFlash('error', $this->t('upload.error.no_file'));

            return $this->redirectToFolder($folder, $request);
        }

        $this->em->flush();
        $this->activityLogger->record('document.upload', [
            'folder' => $folder->getName(),
            'count'  => $created,
        ], $centre);
        $this->addFlash('success', $this->translator->trans('upload.flash.created', ['%count%' => $created], 'document_content'));

        foreach ($pendingReviewDocs as $document) {
            $revision = $document->getRevisions()->first();
            if ($revision instanceof DocumentRevision) {
                $this->reviewNotifier->notifyReviewers($revision);
            }
        }

        return $this->redirectToFolder($folder, $request);
    }

    #[Route('/documentos/{documentId}/revisiones', name: 'app_folder_document_new_revision', methods: ['POST'])]
    public function uploadRevision(string $folderId, string $documentId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $folder   = $this->requireFolder($folderId, $centre);
        $document = $this->requireDocument($documentId, $folder);
        $teacher  = $this->requireTeacher();
        // Whoever manages the document, or the author of a rejected revision answering it.
        if (!$this->access->canManageDocumentAsUploader($teacher, $document) && !$this->access->canResubmitRejected($teacher, $document)) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid('folder_document_revision_' . $documentId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        // A model is changed in its editor: a file would be in force instead of it, and nobody could fill it in any more.
        $model = $this->formModels->findByDocument($document);
        if ($model !== null) {
            $this->addFlash('error', $this->t('revision.error.is_model'));

            return $this->isGranted(QualityVoter::MANAGE, $centre)
                ? $this->redirectToRoute('app_form_model_edit', ['id' => $model->getId()->toRfc4122()])
                : $this->redirectToFolder($folder, $request);
        }

        // Somebody is writing the next version in the application: a file in the middle would leave that draft starting from an old one.
        if ($this->drafts->findByDocument($document) !== null) {
            $this->addFlash('error', $this->t('revision.error.being_written'));

            return $this->redirectToFolder($folder, $request);
        }
        // Somebody still has to check a version: confirming it later would put it in force over this newer one.
        if ($document->getPendingRevision()?->getCurrentStep()?->isAdded() === true) {
            $this->addFlash('error', $this->t('revision.error.being_checked'));

            return $this->redirectToFolder($folder, $request);
        }

        $file    = $request->files->get('file');
        $problem = $this->uploadLimits->fileProblem($file);
        if ($problem !== null) {
            $this->addFlash('error', $problem);

            return $this->redirectToFolder($folder, $request);
        }
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', $this->t('upload.error.no_file'));

            return $this->redirectToFolder($folder, $request);
        }
        if (!$folder->acceptsFile($file->getClientOriginalName(), $file->getMimeType() ?? '')) {
            $this->addFlash('error', $this->translator->trans('upload.error.file_format_not_allowed', [
                '%filename%' => $file->getClientOriginalName(),
            ], 'document_content'));

            return $this->redirectToFolder($folder, $request);
        }

        $reviewer = $this->chosenReviewer($request, $folder, $teacher);
        if ($reviewer === false) {
            return $this->redirectToFolder($folder, $request);
        }

        $canManage = $this->access->canManageFolder($teacher, $folder);
        $version   = $document->getNextVersion();
        if ($canManage && $request->request->has('version')) {
            $minimum          = $this->versioning->minimum($centre);
            $typed            = trim($request->request->getString('version'));
            $requestedVersion = (int) $typed;
            // A blank field is not "0": with a minimum of 0 it would otherwise pass for the lowest number.
            if ($typed === '' || !is_numeric($typed) || $requestedVersion < $minimum) {
                $this->addFlash('error', $this->translator->trans('revision.error.invalid_version', ['%min%' => $minimum], 'document_content'));

                return $this->redirectToFolder($folder, $request);
            }
            if ($document->hasVersion($requestedVersion)) {
                $this->addFlash('error', $this->translator->trans('revision.error.version_in_use', [
                    '%version%' => $requestedVersion,
                ], 'document_content'));

                return $this->redirectToFolder($folder, $request);
            }
            $version = $requestedVersion;
        }

        $content      = (string) file_get_contents($file->getPathname());
        $documentFile = $this->documentCreation->storeFile($content, $file->getMimeType() ?? 'application/octet-stream', $file->getClientOriginalName());

        $revision     = $this->documentCreation->addRevision($document, $documentFile, $teacher, version: $version, reviewer: $reviewer);

        $this->em->flush();
        $this->activityLogger->record('document.revision_upload', [
            'folder'   => $folder->getName(),
            'document' => $document->getName(),
            'version'  => $version,
        ], $centre);

        $this->addFlash('success', $this->t('revision.flash.uploaded'));

        if ($revision->isPendingReview()) {
            $this->reviewNotifier->notifyReviewers($revision);
        }

        return $this->redirectToFolder($folder, $request);
    }

    #[Route('/documentos/{documentId}/revisiones/{revisionId}/descargar', name: 'app_folder_document_revision_download', methods: ['GET'])]
    public function download(string $folderId, string $documentId, string $revisionId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $folder   = $this->requireFolder($folderId, $centre);
        $document = $this->requireDocument($documentId, $folder);
        $this->denyAccessUnlessGranted(DocumentVoter::VIEW, $document);

        $revision = $this->revisions->findByIdAndDocument($revisionId, $document);
        if ($revision === null) {
            throw $this->createNotFoundException();
        }

        $file = $revision->getFile();

        // `?ver=1` asks to see it in the browser (the "Ver" link); a type the browser cannot show safely downloads as usual.
        $inline = $request->query->getBoolean('ver') && $this->downloadResponder->isPreviewable($file->getMimeType());

        $this->activityLogger->record($inline ? 'document.view' : 'document.download', [
            'folder'   => $folder->getName(),
            'document' => $document->getName(),
            'version'  => $revision->getVersion(),
        ], $centre);

        return $this->downloadResponder->respond($file->getContent(), $file->getMimeType(), $this->downloadFilename($document, $file), $inline);
    }

    /**
     * The document's own name, keeping the extension of the file that was actually uploaded — for
     * an activity's own submission, prefixed with the activity's own "submission prefix" setting if
     * it has one, its title otherwise (unless the prefix is exactly "-", meaning no prefix at all),
     * and, when it's an Individual-scope activity (so this document belongs to one specific
     * teacher, not shared by everyone holding a profile), suffixed with that teacher's name: an
     * otherwise anonymous "Tutor/a.pdf" downloads as "Programación didáctica - Tutor/a - García,
     * Ana.pdf". A plain document-tree file (no activity) keeps just its own name, as before. See
     * ActivitySubmissionFilenameBuilder, shared with FolderZipExporter's own entry names.
     */
    private function downloadFilename(Document $document, DocumentFile $file): string
    {
        $extension = pathinfo($file->getOriginalFilename(), PATHINFO_EXTENSION);
        $name      = implode(' - ', $this->submissionFilename->nameParts($document));

        return $extension === '' ? $name : $name . '.' . $extension;
    }

    /**
     * Downloads the whole folder as a ZIP — one file per document (its active revision). A folder
     * organised by upload profile puts each profile's documents in a subdirectory named after the
     * profile; see FolderZipExporter. Gated by plain folder visibility, exactly like the
     * single-revision download above.
     */
    #[Route('/descargar-zip', name: 'app_folder_download_zip', methods: ['GET'])]
    public function downloadZip(string $folderId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $folder = $this->requireFolder($folderId, $centre);
        $this->denyAccessUnlessGranted(FolderVoter::VIEW, $folder);

        // An activity's folder: which academic year(s), as picked on screen — see ActivityFolderCycleFilter.
        $cycle = $request->query->getString('curso');

        $logData = ['folder' => $folder->getName()];
        if ($cycle !== '') {
            $logData['cycle'] = $cycle;
        }
        $this->activityLogger->record('folder.download_zip', $logData, $centre);

        return $this->folderZipExporter->export($folder, $cycle);
    }

    #[Route('/documentos/{documentId}/revisiones/{revisionId}/aprobar', name: 'app_folder_document_revision_approve', methods: ['POST'])]
    public function approve(string $folderId, string $documentId, string $revisionId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $folder   = $this->requireFolder($folderId, $centre);
        $document = $this->requireDocument($documentId, $folder);
        $teacher  = $this->requireTeacher();
        if (!$this->isCsrfTokenValid('folder_document_revision_review_' . $revisionId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $revision = $this->revisions->findByIdAndDocument($revisionId, $document);
        if ($revision === null) {
            throw $this->createNotFoundException();
        }

        $review = $revision->getCurrentStep()?->isReview() === true;
        try {
            $this->refuseIfDecided($revision, $request);
            $this->reviewer->approve($revision, $teacher, $request->request->getString('reviewResult'), $centre);
            $this->addFlash('success', $this->t($review ? 'review.flash.confirmed' : 'review.flash.approved'));
        } catch (WritingException $e) {
            $this->addFlash('error', $e->trans($this->translator));
        }

        return $this->redirectToFolder($folder, $request);
    }

    #[Route('/documentos/{documentId}/revisiones/{revisionId}/rechazar', name: 'app_folder_document_revision_reject', methods: ['POST'])]
    public function reject(string $folderId, string $documentId, string $revisionId, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $folder   = $this->requireFolder($folderId, $centre);
        $document = $this->requireDocument($documentId, $folder);
        $teacher  = $this->requireTeacher();
        if (!$this->isCsrfTokenValid('folder_document_revision_review_' . $revisionId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $revision = $this->revisions->findByIdAndDocument($revisionId, $document);
        if ($revision === null) {
            throw $this->createNotFoundException();
        }

        $review = $revision->getCurrentStep()?->isReview() === true;
        try {
            $this->refuseIfDecided($revision, $request);
            $this->reviewer->reject($revision, $teacher, $request->request->getString('reviewResult'), $centre);
            $this->addFlash('success', $this->t($review ? 'review.flash.returned' : 'review.flash.rejected'));
        } catch (WritingException $e) {
            $this->addFlash('error', $e->trans($this->translator));
        }

        return $this->redirectToFolder($folder, $request);
    }

    /** The page was showing one step and somebody has decided it since: what is asked for is not about the next one. */
    private function refuseIfDecided(DocumentRevision $revision, Request $request): void
    {
        $seen = $request->request->getString('step');
        if ($seen !== '' && $seen !== $revision->getCurrentStep()?->getId()->toRfc4122()) {
            throw new WritingException('check_settled');
        }
    }

    /** «Revisado por», as picked in the form of an upload; null for nobody, false (having said why) when it cannot be asked. */
    private function chosenReviewer(Request $request, Folder $folder, Teacher $teacher): ProfileAssignmentRow|false|null
    {
        try {
            return $this->priorReviewers->chosen($request->request->getString('checker', PriorReviewers::NONE), $folder, $teacher);
        } catch (WritingException $e) {
            $this->addFlash('error', $e->trans($this->translator));

            return false;
        }
    }

    private function requireFolder(string $folderId, EducationalCentre $centre): Folder
    {
        return $this->folders->findByIdAndCentre($folderId, $centre) ?? throw $this->createNotFoundException();
    }

    private function requireDocument(string $documentId, Folder $folder): Document
    {
        $document = $this->documents->findByIdAndFolder($documentId, $folder);
        if ($document === null) {
            throw $this->createNotFoundException();
        }

        return $document;
    }

    private function requireTeacher(): Teacher
    {
        $user = $this->getUser();
        if (!$user instanceof Teacher) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * These routes are also submitted from the Actividades page (a submission's Document lives in
     * an activity's folder, but the folder itself may not be reachable from the document tree for
     * the current teacher, or the teacher simply wants to stay where they were) — redirect back to
     * wherever the form was submitted from when that's a same-origin page, falling back to the
     * document tree only when there's no usable referer.
     */
    private function redirectToFolder(Folder $folder, Request $request): Response
    {
        $referer = $request->headers->get('referer');
        if ($referer !== null && str_starts_with($referer, $request->getSchemeAndHttpHost() . '/')) {
            return $this->redirect($referer);
        }

        return $this->redirectToRoute('app_document_tree', [
            'section' => $folder->getDocumentSection()->getId()->toRfc4122(),
            'folder'  => $folder->getId()->toRfc4122(),
        ]);
    }

    private function translationDomain(): string
    {
        return 'document_content';
    }
}
