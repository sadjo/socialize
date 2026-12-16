<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Domain\Account\AccountUser;
use App\Core\Domain\Account\User;
use App\Integration\Mastodon\Application\MastodonLogin;
use App\Integration\Mastodon\Domain\MastodonUser;
use App\Web\Security\LinkedAccounts;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;

/**
 * Plusieurs comptes connectés à la fois : bascule vers un compte gardé, ou oubli d'un compte. L'ajout d'un compte passe
 * par l'écran de connexion (/connexion?ajout=1) ; LinkedAccountsListener garde alors le compte quitté.
 */
#[IsGranted('IS_AUTHENTICATED')]
final class AccountSwitchController extends AbstractController
{
    public function __construct(
        private readonly LinkedAccounts $accounts,
    ) {
    }

    #[Route('/comptes/{key}/basculer', name: 'app_account_switch', requirements: ['key' => '[0-9a-f]{20}'], methods: ['POST'])]
    public function switch(string $key, Request $request, Security $security): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('account-switch', $request->request->getString('_token'))) {
            return $this->invalidToken();
        }
        $user = $this->accounts->find($key);
        if (!$user instanceof AccountUser) {
            $this->addFlash('error', 'Ce compte n’est plus connecté : connectez-vous de nouveau.');

            return $this->redirectToRoute('app_login', ['ajout' => 1], Response::HTTP_SEE_OTHER);
        }
        // « Rester connecté » rétabli si la personne l'avait choisi sur ce compte (comptes de l'instance seulement).
        $badges = $user instanceof User && $this->accounts->remembered($key) ? [new RememberMeBadge()->enable()] : [];
        try {
            $security->login($user, 'form_login', 'main', $badges);
        } catch (AuthenticationException) {
            $this->accounts->forget($key);
            $this->addFlash('error', 'Impossible de basculer vers ce compte : connectez-vous de nouveau.');

            return $this->redirectToRoute('app_login', ['ajout' => 1], Response::HTTP_SEE_OTHER);
        }
        $this->addFlash('success', \sprintf('Vous utilisez maintenant le compte @%s.', $user->getAccount()->getAcct()));

        return $this->redirectToRoute('app_home', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/comptes/{key}/retirer', name: 'app_account_forget', requirements: ['key' => '[0-9a-f]{20}'], methods: ['POST'])]
    public function forget(string $key, Request $request, MastodonLogin $mastodon): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('account-switch', $request->request->getString('_token'))) {
            return $this->invalidToken();
        }
        $user = $this->accounts->forget($key);
        if ($user instanceof MastodonUser) {
            $mastodon->logout($user);
        }
        if ($user instanceof AccountUser) {
            $this->addFlash('success', \sprintf('Le compte @%s est déconnecté.', $user->getAccount()->getAcct()));
        }

        return $this->redirectToRoute('app_home', status: Response::HTTP_SEE_OTHER);
    }

    private function invalidToken(): RedirectResponse
    {
        $this->addFlash('error', 'Jeton de sécurité invalide. Rechargez la page et réessayez.');

        return $this->redirectToRoute('app_home', status: Response::HTTP_SEE_OTHER);
    }
}
