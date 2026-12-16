<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Domain\Account\AccountUser;
use App\Integration\Mastodon\Application\MastodonLogin;
use App\Integration\Mastodon\Domain\MastodonUser;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;

/**
 * Tient à jour les autres comptes connectés (LinkedAccounts).
 *
 * Connexion à un autre compte alors qu'on est déjà connecté (formulaire, Mastodon, bascule) : le compte quitté est
 * gardé, celui qui devient actif sort de la liste. Le cookie « Rester connecté » du compte quitté est effacé si le
 * nouveau compte n'en pose pas : il ramènerait sinon l'ancien compte à l'expiration de la session.
 *
 * Déconnexion : tous les comptes sont déconnectés ; les jetons Mastodon des comptes gardés sont révoqués, comme
 * celui du compte actif (MastodonLogoutListener). Avant l'invalidation de la session, qui efface la liste.
 */
final readonly class LinkedAccountsListener
{
    public const string REMEMBER_ME_COOKIE = 'REMEMBERME';

    public function __construct(
        private LinkedAccounts $accounts,
        private MastodonLogin $mastodon,
        #[Autowire(service: 'security.authenticator.remember_me_handler.main')]
        private RememberMeHandlerInterface $rememberMe,
    ) {
    }

    #[AsEventListener]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        if ('main' !== $event->getFirewallName()) {
            return;
        }
        $user = $event->getUser();
        $previous = $event->getPreviousToken()?->getUser();
        if ($user instanceof AccountUser) {
            $this->accounts->forget($user);
        }
        if (!$previous instanceof AccountUser || !$user instanceof AccountUser || $this->accounts->keyOf($previous) === $this->accounts->keyOf($user)) {
            return;
        }
        $request = $event->getRequest();
        $this->accounts->keep($previous, $request->cookies->has(self::REMEMBER_ME_COOKIE));

        $badge = $event->getPassport()->hasBadge(RememberMeBadge::class) ? $event->getPassport()->getBadge(RememberMeBadge::class) : null;
        if ($request->cookies->has(self::REMEMBER_ME_COOKIE) && (!$badge instanceof RememberMeBadge || !$badge->isEnabled())) {
            $this->rememberMe->clearRememberMeCookie();
        }
    }

    #[AsEventListener(event: LogoutEvent::class, priority: 64)]
    public function onLogout(): void
    {
        foreach ($this->accounts->all() as ['key' => $key, 'user' => $user]) {
            $this->accounts->forget($key);
            if ($user instanceof MastodonUser) {
                $this->mastodon->logout($user);
            }
        }
    }
}
