<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\CurrentCentre;
use App\Entity\DocumentOutline;
use App\Entity\EducationalCentre;
use App\Repository\DocumentOutlineRepository;
use App\Security\Voter\QualityVoter;
use App\Service\Writing\OutlineLibrary;
use App\Service\Writing\WritingException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The outlines («guiones») to start writing documents from, for whoever manages quality in the centre. Everybody else only chooses one
 * when starting a document (WrittenDocumentController::new()).
 */
#[Route('/arbol-documental/guiones')]
final class DocumentOutlineController extends AbstractController
{
    public function __construct(
        private readonly DocumentOutlineRepository $outlines,
        private readonly OutlineLibrary $library,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('', name: 'app_document_tree_outlines', methods: ['GET'])]
    public function index(#[CurrentCentre] EducationalCentre $centre): Response
    {
        $this->denyAccessUnlessGranted(QualityVoter::MANAGE, $centre);

        return $this->render('writing/outlines.html.twig', ['centre' => $centre, 'outlines' => $this->outlines->findByCentre($centre)]);
    }

    #[Route('/ejemplos', name: 'app_document_tree_outlines_examples', methods: ['POST'])]
    public function examples(Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $this->denyAccessUnlessGranted(QualityVoter::MANAGE, $centre);
        $this->checkToken($request, 'document_outlines');
        $added = $this->library->loadExamples($centre);
        $this->addFlash('success', $this->translator->trans('outline.flash.examples', ['%count%' => $added], 'writing'));

        return $this->redirectToRoute('app_document_tree_outlines');
    }

    #[Route('/nuevo', name: 'app_document_tree_outline_new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        return $this->form($request, $centre, null);
    }

    #[Route('/{id}', name: 'app_document_tree_outline', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        return $this->form($request, $centre, $this->requireOutline($id, $centre));
    }

    /** The buttons of the list: `up`, `down`, `on`, `off`, `duplicate` and `delete`. */
    #[Route('/{id}/{action}', name: 'app_document_tree_outline_action', requirements: ['id' => Requirement::UUID, 'action' => 'up|down|on|off|duplicate|delete'], methods: ['POST'])]
    public function act(string $id, string $action, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $outline = $this->requireOutline($id, $centre);
        $this->checkToken($request, 'document_outline_' . $id);
        match ($action) {
            'up'        => $this->library->move($outline, -1),
            'down'      => $this->library->move($outline, 1),
            'on'        => $this->library->setActive($outline, true),
            'off'       => $this->library->setActive($outline, false),
            'duplicate' => $this->library->duplicate($outline),
            default     => $this->library->delete($outline),
        };
        if ($action === 'delete') {
            $this->addFlash('success', $this->translator->trans('outline.flash.deleted', [], 'writing'));
        }

        return $this->redirectToRoute('app_document_tree_outlines');
    }

    private function form(Request $request, EducationalCentre $centre, ?DocumentOutline $outline): Response
    {
        $this->denyAccessUnlessGranted(QualityVoter::MANAGE, $centre);
        $name        = $outline?->getName() ?? '';
        $description = $outline?->getDescription() ?? '';
        $content     = $outline?->getContent() ?? '';
        $error       = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($request, 'document_outline_' . ($outline?->getId()->toRfc4122() ?? 'new'));
            $name        = trim($request->request->getString('name'));
            $description = trim($request->request->getString('description'));
            $content     = $request->request->getString('content');
            try {
                if ($name === '') {
                    throw new WritingException('name_required');
                }
                $this->library->save($outline ?? new DocumentOutline($centre, $name), $name, $description, $content);
                $this->addFlash('success', $this->translator->trans('outline.flash.saved', [], 'writing'));

                return $this->redirectToRoute('app_document_tree_outlines');
            } catch (WritingException $e) {
                $error = $e->trans($this->translator);
            }
        }

        return $this->render('writing/outline.html.twig', [
            'centre'      => $centre,
            'outline'     => $outline,
            'name'        => $name,
            'description' => $description,
            'content'     => $content,
            'error'       => $error,
        ], new Response(status: $error === null ? 200 : 422));
    }

    private function requireOutline(string $id, EducationalCentre $centre): DocumentOutline
    {
        $this->denyAccessUnlessGranted(QualityVoter::MANAGE, $centre);

        return $this->outlines->findByIdAndCentre($id, $centre) ?? throw $this->createNotFoundException();
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }
}
