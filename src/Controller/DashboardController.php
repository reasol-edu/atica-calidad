<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\CurrentCentre;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Service\SettingsManager;
use App\Twig\Components\DashboardWelcomeComponent;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class DashboardController extends AbstractController
{
    #[Route('/', name: 'app_dashboard')]
    public function index(#[CurrentCentre] EducationalCentre $centre): Response
    {
        return $this->render('dashboard/index.html.twig');
    }

    /** «Entendido» on the welcome card: closed for good for this teacher, whatever the device. */
    #[Route('/inicio/bienvenida/cerrar', name: 'app_dashboard_welcome_dismiss', methods: ['POST'])]
    public function dismissWelcome(Request $request, SettingsManager $settings): Response
    {
        $teacher = $this->getUser();
        if (!$teacher instanceof Teacher
            || !$this->isCsrfTokenValid('dismiss_welcome', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        // Someone using «Acceder como» is not shown the card, and must not close it for its owner either.
        if (!$this->isGranted('IS_IMPERSONATOR')) {
            $settings->save('teacher', DashboardWelcomeComponent::SETTING, 'false', null, $teacher);
        }

        return $this->redirectToRoute('app_dashboard');
    }
}
