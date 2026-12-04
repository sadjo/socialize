<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Installer l'app » : installation de Socialize en web app sur l'écran d'accueil. Le navigateur détecte l'appareil
 * (install_controller) : il propose l'installation directe quand il le peut, sinon la procédure illustrée qui convient.
 */
final class InstallController extends AbstractController
{
    #[Route('/installer', name: 'app_install', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function index(): Response
    {
        return $this->render('install/index.html.twig');
    }
}
