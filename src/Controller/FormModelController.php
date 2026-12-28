<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Approval\PriorReviewers;
use App\Service\Writing\WritingException;
use App\Attribute\CurrentCentre;
use App\Entity\EducationalCentre;
use App\Entity\FormModel;
use App\Entity\FormUpdatePolicy;
use App\Model\ProfileAssignmentRow;
use App\Entity\Teacher;
use App\Repository\FolderRepository;
use App\Repository\FormModelRepository;
use App\Service\ProfileAssignmentRowBuilder;
use App\Security\Voter\FolderVoter;
use App\Security\Voter\QualityVoter;
use App\Service\DocumentRevisionReviewer;
use App\Service\Form\FieldType;
use App\Service\Form\FormDataNormalizer;
use App\Service\Form\FormDefinition;
use App\Service\Form\FormDefinitionNormalizer;
use App\Service\Form\FormDeliveredData;
use App\Service\Form\FormDeliveredRows;
use App\Service\Form\FormException;
use App\Service\Form\FormModelService;
use App\Service\Form\FormResolver;
use App\Service\Form\FormUpdateService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The document models ("modelos"): the list, creating one, the editor (which saves the draft as it is changed), the preview and
 * sending a draft to review. Whoever manages quality (QualityVoter::MANAGE) creates and edits models; approving a revision is
 * the review of the folder it lives in, with the usual screens.
 */
#[Route('/modelos')]
class FormModelController extends AbstractController
{
    public function __construct(
        private readonly FormModelRepository $models,
        private readonly FolderRepository $folders,
        private readonly ProfileAssignmentRowBuilder $rows,
        private readonly FormModelService $service,
        private readonly FormUpdateService $updates,
        private readonly \App\Service\Form\FormSourceChoices $sourceChoices,
        private readonly \App\Repository\IndicatorFormSourceRepository $indicatorSources,
        private readonly FormDefinitionNormalizer $definitions,
        private readonly FormDataNormalizer $data,
        private readonly FormResolver $resolver,
        private readonly \App\Service\Form\FormListOptions $lists,
        private readonly \App\Service\Form\FormLayoutResolver $layouts,
        private readonly \App\Service\Form\FormPdfBuilder $pdf,
        private readonly TranslatorInterface $translator,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly DocumentRevisionReviewer $reviewer,
        private readonly \App\Service\Approval\ApprovalCircuit $circuit,
        private readonly PriorReviewers $priorReviewers,
        private readonly \App\Repository\ActivityRepository $activities,
        private readonly \App\Repository\FormModelRevisionRepository $modelRevisions,
    ) {}

    #[Route('', name: 'app_form_models', methods: ['GET'])]
    public function index(#[CurrentCentre] EducationalCentre $centre): Response
    {
        $this->denyAccessUnlessGranted(QualityVoter::MANAGE, $centre);

        $folders = [];
        foreach ($this->folders->findAllByCentre($centre) as $folder) {
            $folders[] = ['id' => $folder->getId()->toRfc4122(), 'label' => $folder->getDocumentSection()->getName() . ' › ' . $folder->getName()];
        }
        usort($folders, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        // The activities delivered by filling each model, linked from its row (as is its folder, in the tree).
        $activitiesByModel = [];
        foreach ($this->activities->findUsingAFormModel($centre) as $activity) {
            if ($activity->isForm()) {
                $activitiesByModel[$activity->getFormModel()?->getId()->toRfc4122()][] = $activity;
            }
        }

        // What the list needs of each model (the client filters, sorts and groups with it): where it lives, its status flags and when
        // it last changed (the draft or the latest revision, whichever is newer).
        $rows    = [];
        $inForce = $this->modelRevisions->findAllInForceByCentre($centre);
        foreach ($this->models->findByCentre($centre) as $model) {
            $document = $model->getDocument();
            $pending  = $document->getPendingRevision();
            $updated  = $model->getDraftUpdatedAt();
            $latest   = null;
            foreach ($document->getRevisions() as $revision) {
                if ($latest === null || $revision->getRevisedAt() > $latest) {
                    $latest = $revision->getRevisedAt();
                }
            }
            if ($latest !== null && $latest > $updated) {
                $updated = $latest;
            }
            // A draft with changes not yet sent: it is newer than the latest revision (or there is no revision at all).
            $draftAhead = $latest === null || $model->getDraftUpdatedAt() > $latest;

            // In force there is a file uploaded as a version (from before it was refused): nobody can fill the model in.
            $replaced = $document->getActiveRevision() !== null && !isset($inForce[$model->getId()->toRfc4122()]);

            $rows[] = [
                'model'      => $model,
                'replaced'   => $replaced,
                'section'    => $document->getFolder()->getDocumentSection()->getName(),
                'active'     => $document->getActiveRevision(),
                'pending'    => $pending,
                'draftAhead' => $draftAhead,
                'attention'  => $pending !== null || $draftAhead || $replaced,
                'updated'    => $updated,
                'activities' => $activitiesByModel[$model->getId()->toRfc4122()] ?? [],
            ];
        }

        return $this->render('form/models.html.twig', [
            'centre'  => $centre,
            'rows'    => $rows,
            'folders' => $folders,
        ]);
    }

    #[Route('/nuevo', name: 'app_form_model_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $this->denyAccessUnlessGranted(QualityVoter::MANAGE, $centre);
        if (!$this->isCsrfTokenValid('form_model_create', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $name   = trim($request->request->getString('name'));
        $folder = $this->folders->findByIdAndCentre($request->request->getString('folder'), $centre);
        if ($name === '' || $folder === null) {
            $this->addFlash('error', $this->translator->trans('model.error.create', [], 'forms'));

            return $this->redirectToRoute('app_form_models');
        }

        $model = $this->service->create($folder, mb_substr($name, 0, 255), $request->request->getString('code'));

        return $this->redirectToRoute('app_form_model_edit', ['id' => $model->getId()->toRfc4122()]);
    }

    #[Route('/{id}', name: 'app_form_model_edit', methods: ['GET'])]
    public function edit(string $id, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $model   = $this->requireModel($id, $centre);
        $sources = $this->sourceChoices->forCentre($centre, $model);

        // The indicators already fed from the documents of this model (any activity that uses it), with the field each one reads.
        $labels = [];
        foreach ($sources as $source) {
            foreach ($source['fields'] as $field) {
                $labels[$source['id'] . '|' . $field['key']] = $field['label'];
            }
        }
        $indicators = [];
        foreach ($this->indicatorSources->findByModel($model) as $feed) {
            $indicator    = $feed->getIndicator();
            $indicators[] = [
                'id'          => $indicator->getId()->toRfc4122(),
                'name'        => $indicator->getName(),
                'active'      => $indicator->isActive(),
                'activity'    => implode(', ', array_map(static fn (\App\Entity\Activity $a): string => $a->getTitle(), $feed->getActivities())),
                'field'       => $labels[$feed->getActivity()->getId()->toRfc4122() . '|' . $feed->getFieldKey()] ?? null,
                'aggregation' => $feed->getAggregation(),
            ];
        }

        return $this->render('form/model_editor.html.twig', [
            'centre'   => $centre,
            'model'    => $model,
            'document' => $model->getDocument(),
            'impact'   => $this->updates->impact($model),
            'indicatorSources' => $sources,
            'modelIndicators'  => $indicators,
            'hasRevisions' => $model->getDocument()->getRevisions()->count() > 0,
            'canApprove'   => $this->canApprove($model),
            'checkers'     => $this->priorReviewers->offered($model->getDocument()->getFolder(), $this->teacher()),
            // The header, footer, orientation and font scale of the model, and the header and footer it would have without its own.
            'layout'    => $this->definitions->normalize($model->getDraftDefinition())['layout'],
            'inherited' => $this->layouts->inherited($centre),
            'editor'   => [
                'problems'   => $this->translateProblems($this->service->problems($this->definitions->normalize($model->getDraftDefinition()), $centre, $model)),
                'changes'    => $this->service->changes($model),
                'requiresReview' => $model->getDocument()->getFolder()->requiresApproval(),
                'definition' => ['approval' => FormDefinition::approvalSteps($model->getDraftDefinition())] + $model->getDraftDefinition(),
                'version'    => $model->getDraftVersion(),
                'code'       => $model->getCode(),
                'saveUrl'    => $this->generateUrl('app_form_model_save', ['id' => $id]),
                'csrf'       => $this->csrf->getToken('form_model_' . $id)->getValue(),
                // As in a folder's permissions: whole profiles, intermediate elements and subprofiles. hasList: a whole profile of a list, whose
                // step can be limited to the subprofile of the document's element.
                'profiles'   => array_map(static fn (ProfileAssignmentRow $r): array => ['key' => $r->key(), 'name' => $r->displayName, 'hasList' => $r->listItem === null && $r->profile->getListItem() !== null], $this->rows->buildActiveRowsForPicker($centre)),
                // The lists of Responsabilidades a choice can take its options from, with what each offers now.
                'lists'      => $this->lists->pickable($centre),
                // The models a table of deliveries can read (another one of the centre, with a revision in force), and where to ask for
                // the named fields of each (__ID__ is its id).
                'deliveryModels' => $this->deliveryModels($centre, $model),
                'fieldsUrl'      => $this->generateUrl('app_form_model_named_fields', ['id' => '__ID__']),
            ],
        ]);
    }

    /**
     * Saves the draft: JSON { version, code, definition }. Answers { version, problems } — a draft with problems is saved all the
     * same, the problems are what stops it from being sent to review.
     */
    #[Route('/{id}/borrador', name: 'app_form_model_save', methods: ['POST'])]
    public function save(string $id, Request $request, #[CurrentCentre] EducationalCentre $centre): JsonResponse
    {
        $model = $this->requireModel($id, $centre);
        if (!$this->isCsrfTokenValid('form_model_' . $id, $request->headers->get('X-CSRF-Token', ''))) {
            return new JsonResponse(['error' => 'csrf'], Response::HTTP_FORBIDDEN);
        }

        if (strlen($request->getContent()) > FormDefinition::MAX_REQUEST_BYTES) {
            return new JsonResponse(['error' => 'too_large', 'message' => $this->translator->trans('editor.too_large', [], 'forms')], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !is_array($payload['definition'] ?? null)) {
            return new JsonResponse(['error' => 'bad_request'], Response::HTTP_BAD_REQUEST);
        }

        try {
            /** @var array<string, mixed> $definition */
            $definition = $payload['definition'];
            $model->setCode(is_string($payload['code'] ?? null) ? mb_substr($payload['code'], 0, 40) : null);
            $this->service->saveDraft($model, $definition, FormDefinition::int($payload['version'] ?? 0), $this->teacher());
        } catch (FormException $e) {
            return new JsonResponse(['error' => 'stale', 'message' => $this->translator->trans('model.' . $e->getMessage(), [], 'forms'), 'version' => $model->getDraftVersion()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse([
            'version'    => $model->getDraftVersion(),
            'definition' => ['approval' => FormDefinition::approvalSteps($model->getDraftDefinition())] + $model->getDraftDefinition(),
            'problems'   => $this->translateProblems($this->service->problems($model->getDraftDefinition(), $centre, $model)),
            'changes'    => $this->service->changes($model),
        ]);
    }

    #[Route('/{id}/vista', name: 'app_form_model_preview', methods: ['GET'])]
    public function preview(string $id, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $model      = $this->requireModel($id, $centre);
        // Blank: the rows taken from a list are all its items.
        $definition = $this->lists->expand($this->definitions->normalize($model->getDraftDefinition()), $centre);

        return $this->render('form/preview.html.twig', [
            'centre'   => $centre,
            'title'    => $model->getDocument()->getName(),
            'code'     => $model->getCode(),
            'sections' => $this->resolver->resolve($definition, $this->data->sample($definition), ['centre' => $centre->getName(), 'activity' => $model->getDocument()->getName(), 'slot' => '', 'year' => '', 'date' => '']),
            'backUrl'  => $this->generateUrl('app_form_model_edit', ['id' => $id]),
            'blank'    => true,
        ]);
    }

    /** The draft of a model as the PDF it will give (blank, with its header and footer, orientation and font scale), to look at before sending it. */
    #[Route('/{id}/vista.pdf', name: 'app_form_model_preview_pdf', methods: ['GET'])]
    public function previewPdf(string $id, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $model      = $this->requireModel($id, $centre);
        $document   = $model->getDocument();
        $definition = $this->lists->expand($this->definitions->normalize($model->getDraftDefinition()), $centre);
        $content    = $this->pdf->build(
            $definition,
            $this->data->sample($definition),
            $centre,
            $document->getName(),
            $model->getCode(),
            $document->getNextVersion(),
            true,
            ['centre' => $centre->getName(), 'activity' => $document->getName(), 'slot' => '', 'year' => '', 'date' => ''],
            null,
            null,
            null,
            false,
            true, // a draft: the "BORRADOR" watermark
        );

        $response = new Response($content);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', 'inline; filename="vista-previa.pdf"');

        return $response;
    }

    #[Route('/{id}/enviar', name: 'app_form_model_send', methods: ['POST'])]
    public function send(string $id, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $model = $this->requireModel($id, $centre);
        if (!$this->isCsrfTokenValid('form_model_send_' . $id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        // «Aprobar nueva revisión»: whoever may review the model's folder sends it and approves it in one go.
        $approve = $request->request->getString('approve') === '1';
        if ($approve && !$this->canApprove($model)) {
            throw $this->createAccessDeniedException();
        }

        try {
            $description = trim($request->request->getString('description'));
            $mandatory   = $request->request->getString('policy') === FormUpdatePolicy::Mandatory->value;
            $deadline    = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->request->getString('deadline'));
            $revision    = $this->service->sendToReview(
                $model,
                $this->teacher(),
                $description === '' ? null : mb_substr($description, 0, 2000),
                $mandatory ? FormUpdatePolicy::Mandatory : FormUpdatePolicy::Optional,
                $deadline === false ? null : $deadline,
                !$approve,
                // «Aprobar nueva revisión» is one step, theirs: nobody is asked to look at it before.
                $approve ? null : $this->priorReviewers->chosen($request->request->getString('checker', PriorReviewers::NONE), $model->getDocument()->getFolder(), $this->teacher()),
            );
        } catch (WritingException $e) {
            $this->addFlash('error', $e->trans($this->translator));

            return $this->redirectToRoute('app_form_model_edit', ['id' => $id]);
        } catch (FormException $e) {
            $this->addFlash('error', $this->translator->trans('model.' . $e->getMessage(), [], 'forms'));

            return $this->redirectToRoute('app_form_model_edit', ['id' => $id]);
        }

        // The same approval as from the folder (version in force, blank PDF with its date, log, e-mail to who sent it).
        if ($approve && $revision->isPendingReview()) {
            $this->reviewer->approve($revision, $this->teacher(), null, $centre);
            $this->addFlash('success', $this->translator->trans('model.flash.sent_approved', ['%version%' => $revision->getVersion()], 'forms'));

            return $this->redirectToRoute('app_form_models');
        }

        $this->addFlash('success', $this->translator->trans($revision->isPendingReview() ? 'model.flash.sent_pending' : 'model.flash.sent_active', ['%version%' => $revision->getVersion()], 'forms'));

        return $this->redirectToRoute('app_form_models');
    }

    /** Whoever edits the model may also approve its revisions: its folder asks for review and they can review it. */
    /**
     * The fields of a model that a table of deliveries can read (FormDeliveredData::namedFields()), from its revision in force, in the
     * order of the document: name, label, section, type and the type of the column that shows it.
     */
    #[Route('/{id}/campos-con-nombre', name: 'app_form_model_named_fields', methods: ['GET'])]
    public function namedFields(string $id, #[CurrentCentre] EducationalCentre $centre): JsonResponse
    {
        $model = $this->requireModel($id, $centre);
        $force = $this->modelRevisions->findInForce($model);
        if ($force === null) {
            return new JsonResponse(['fields' => [], 'tables' => []]);
        }

        $sectionOf = [];
        foreach (FormDefinition::blocks($force->getDefinition()) as ['block' => $block, 'section' => $section]) {
            $sectionOf[FormDefinition::str($block['key'] ?? '')] = FormDefinition::str($section['title'] ?? '');
        }
        $fields = [];
        foreach (FormDeliveredData::namedFields($force->getDefinition()) as $name => $field) {
            $fields[] = [
                'name'       => $name,
                'label'      => FormDefinition::str($field['label'] ?? ''),
                'section'    => $sectionOf[FormDefinition::str($field['key'] ?? '')] ?? '',
                'fieldType'  => FormDefinition::str($field['fieldType'] ?? ''),
                'columnType' => FormDeliveredData::columnTypeFor(FieldType::of($field))?->value,
                'unit'       => FormDefinition::str($field['unit'] ?? ''),
                'decimals'   => FieldType::of($field) === FieldType::Calculated ?FormDefinition::int($field['decimals'] ?? 2) : null,
                'foot'       => ($field['foot'] ?? false) === true,
            ];
        }

        // The tables whose rows a table of deliveries can read (piece 3): each with the columns that have a name.
        $tables = [];
        foreach (FormDeliveredRows::namedTables($force->getDefinition()) as $name => ['block' => $block, 'columns' => $columns]) {
            $tables[] = [
                'name'    => $name,
                'label'   => FormDefinition::str($block['label'] ?? '') ?: $name,
                'section' => $sectionOf[FormDefinition::str($block['key'] ?? '')] ?? '',
                'columns' => array_map(static fn (string $columnName, array $column): array => [
                    'name'       => $columnName,
                    'label'      => FormDefinition::str($column['label'] ?? ''),
                    'fieldType'  => FormDefinition::str($column['fieldType'] ?? ''),
                    'columnType' => FormDeliveredData::columnTypeFor(FieldType::of($column))?->value,
                    'unit'       => FormDefinition::str($column['unit'] ?? ''),
                    'decimals'   => FieldType::of($column) === FieldType::Calculated ?FormDefinition::int($column['decimals'] ?? 2) : null,
                ], array_keys($columns), array_values($columns)),
            ];
        }

        return new JsonResponse(['fields' => $fields, 'tables' => $tables, 'editUrl' => $this->generateUrl('app_form_model_edit', ['id' => $id])]);
    }

    /** @return list<array{id: string, name: string}> the other models of the centre with a revision in force, by name */
    private function deliveryModels(EducationalCentre $centre, FormModel $model): array
    {
        $out = [];
        foreach ($this->modelRevisions->findAllInForceByCentre($centre) as $id => $revision) {
            if ($id !== $model->getId()->toRfc4122()) {
                $out[] = ['id' => $id, 'name' => $revision->getModel()->getDocument()->getName()];
            }
        }
        usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $out;
    }

    private function canApprove(FormModel $model): bool
    {
        // With more than one step it goes through its circuit, whoever sends it.
        return $this->circuit->decidesAlone($this->teacher(), $model->getDocument());
    }

    private function requireModel(string $id, EducationalCentre $centre): FormModel
    {
        $this->denyAccessUnlessGranted(QualityVoter::MANAGE, $centre);
        $model = $this->models->findByIdAndCentre($id, $centre);
        if ($model === null) {
            throw $this->createNotFoundException();
        }

        return $model;
    }

    private function teacher(): Teacher
    {
        $user = $this->getUser();
        if (!$user instanceof Teacher) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * @param list<array{code: string, params: array<string, string>}> $problems
     *
     * @return list<array{text: string, part: string}> the text and the tab of the editor it belongs to (content, rules or approval)
     */
    private function translateProblems(array $problems): array
    {
        return array_map(fn (array $p): array => [
            'text' => $this->translator->trans('model.problem.' . $p['code'], $p['params'], 'forms'),
            'part' => $p['params']['%part%'] ?? (str_starts_with($p['code'], 'approval_') ? 'approval' : 'content'),
        ], $problems);
    }
}
