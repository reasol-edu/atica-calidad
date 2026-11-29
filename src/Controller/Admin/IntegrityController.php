<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\EducationalCentre;
use App\Repository\EducationalCentreRepository;
use App\Security\Voter\EducationalCentreVoter;
use App\Service\DownloadFilename;
use App\Service\Integrity\RevisionIntegrity;
use App\Service\Integrity\TrustedTimestamper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * «Integridad de los documentos» of a centre (RevisionIntegrity, optional): whether the chain is on, how long it is and when it was
 * last sealed and timestamped; checking it on demand; sealing at once what is in force and still unsealed (after turning it on,
 * instead of waiting for the night); and taking it away for an external audit — the chain as JSON, each timestamp as .tsr.
 */
#[Route('/centro/{centreId}/integridad')]
final class IntegrityController extends AbstractController
{
    public function __construct(
        private readonly EducationalCentreRepository $centres,
        private readonly RevisionIntegrity $integrity,
        private readonly TrustedTimestamper $timestamper,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly \App\Repository\RevisionSealRepository $seals,
    ) {}

    #[Route('', name: 'app_centre_integrity', methods: ['GET'])]
    public function index(string $centreId): Response
    {
        $centre = $this->requireCentre($centreId);

        return $this->render('admin/integrity/index.html.twig', $this->status($centre) + ['report' => null]);
    }

    #[Route('/comprobar', name: 'app_centre_integrity_verify', methods: ['POST'])]
    public function verify(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        $this->checkToken($request, 'integrity_verify_' . $centreId);

        // The chain, the versions and the files' sealed hashes, without reading every file again: a centre's gigabytes of PDF would
        // outlast the request. The full check (every file's content) is app:integrity:verify, from the console or cron.
        return $this->render('admin/integrity/index.html.twig', $this->status($centre) + ['report' => $this->integrity->verify($centre, false)]);
    }

    #[Route('/sellar', name: 'app_centre_integrity_seal', methods: ['POST'])]
    public function seal(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        $this->checkToken($request, 'integrity_seal_' . $centreId);
        if ($this->integrity->isEnabled($centre)) {
            $sealed = $this->integrity->sealMissing($centre);
            $this->addFlash('success', $this->translator->trans('integrity.flash.sealed', ['%count%' => $sealed], 'admin'));
        }

        return $this->redirectToRoute('app_centre_integrity', ['centreId' => $centreId]);
    }

    /** The whole chain, link by link, as sealed: what an auditor recomputes with any SHA-256 tool. */
    #[Route('/cadena.json', name: 'app_centre_integrity_export', methods: ['GET'])]
    public function export(string $centreId): Response
    {
        $centre     = $this->requireCentre($centreId);
        $connection = $this->em->getConnection();
        $response   = new StreamedResponse(static function () use ($connection, $centre): void {
            echo '{"algorithm":"sha256(prev_hash + \"\\n\" + payload)","genesis":"' . RevisionIntegrity::GENESIS . '","links":[';
            $first = true;
            $rows  = $connection->iterateAssociative('SELECT sequence, payload, prev_hash, hash, sealed_at FROM revision_seal WHERE centre_id = ? ORDER BY sequence', [$centre->getId()], ['uuid']);
            foreach ($rows as $row) {
                echo ($first ? '' : ',') . json_encode([
                    'sequence'  => is_numeric($row['sequence']) ? (int) $row['sequence'] : 0,
                    'prev_hash' => $row['prev_hash'],
                    'hash'      => $row['hash'],
                    'payload'   => $row['payload'],
                    'sealed_at' => $row['sealed_at'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $first = false;
            }
            echo ']}';
        });
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        $response->headers->set('Content-Disposition', DownloadFilename::disposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'cadena-de-integridad-' . $centre->getCode() . '.json', 'cadena.json'));

        return $response;
    }

    #[Route('/sellos-de-tiempo/{id}.tsr', name: 'app_centre_integrity_timestamp', methods: ['GET'])]
    public function timestamp(string $centreId, string $id): Response
    {
        $centre = $this->requireCentre($centreId);
        $stamp  = $this->seals->findTimestamp($centre, $id);
        if ($stamp === null) {
            throw $this->createNotFoundException();
        }
        $response = new Response($stamp->getToken(), 200, ['Content-Type' => 'application/timestamp-reply']);
        $response->headers->set('Content-Disposition', DownloadFilename::disposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('sello-%d-%s.tsr', $stamp->getSequence(), substr($stamp->getHash(), 0, 12)), 'sello.tsr'));

        return $response;
    }

    /** @return array<string, mixed> */
    private function status(EducationalCentre $centre): array
    {
        return [
            'centre'      => $centre,
            'enabled'     => $this->integrity->isEnabled($centre),
            'tsa'         => $this->timestamper->isEnabled(),
            'links'       => $this->seals->countByCentre($centre),
            'last'        => $this->seals->findLastOfCentre($centre),
            'timestamps'  => $this->seals->findTimestampsOfCentre($centre, 20),
        ];
    }

    private function requireCentre(string $centreId): EducationalCentre
    {
        $centre = $this->centres->findById($centreId);
        if ($centre === null) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);

        return $centre;
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }
}
