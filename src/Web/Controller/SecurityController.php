<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Application\Account\RegistrationPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    #[Route('/connexion', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(Request $request, AuthenticationUtils $authenticationUtils, RegistrationPolicy $registration): Response
    {
        $error = $authenticationUtils->getLastAuthenticationError();
        // Déjà connecté : l'écran ne s'ouvre que pour ajouter un autre compte (?ajout=1), ou pour redire l'erreur d'une
        // tentative d'ajout (le pare-feu revient alors ici sans paramètre).
        $adding = $this->getUser() instanceof UserInterface;
        if ($adding && !$request->query->has('ajout') && !$error instanceof AuthenticationException) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('security/login.html.twig', [
            'last_email' => $adding && !$error instanceof AuthenticationException ? '' : $authenticationUtils->getLastUsername(),
            'error' => $error,
            'registration_open' => $registration->isOpen(),
            'adding' => $adding,
        ]);
    }

    #[Route('/deconnexion', name: 'app_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepté par le pare-feu de Symfony.');
    }
}
