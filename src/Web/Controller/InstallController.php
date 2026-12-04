<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * « Installer l'app » : installation de Socialize en web app sur l'écran d'accueil. Le navigateur détecte l'appareil
 * (install_controller) : il propose l'installation directe quand il le peut, sinon la procédure illustrée qui convient.
 * Page publique : connecté, dans le menu ; visiteur (lien de l'écran de connexion), en plein écran, sans menu, avec un
 * bouton de retour à la connexion.
 */
final class InstallController extends AbstractController
{
    #[Route('/installer', name: 'app_install', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render($this->getUser() instanceof UserInterface ? 'install/index.html.twig' : 'install/visitor.html.twig');
    }
}
