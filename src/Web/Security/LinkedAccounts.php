<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Domain\Account\AccountUser;
use App\Core\Domain\Account\User;
use App\Integration\Mastodon\Domain\MastodonUser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Autres comptes connectés dans la même session, entre lesquels la personne bascule sans retaper son mot de passe.
 *
 * Chaque compte est gardé en session par sa classe, son identifiant et une empreinte de son secret (mot de passe
 * haché, ou jeton Mastodon) : un mot de passe changé ou une déconnexion Mastodon depuis un autre appareil rendent
 * l'entrée caduque, comme le fait le pare-feu pour le compte actif. Le compte actif n'est jamais dans la liste.
 */
final readonly class LinkedAccounts
{
    public const string SESSION = 'linked_accounts';

    /** Comptes gardés en plus du compte actif ; au-delà, le plus ancien est oublié. */
    public const int MAX = 5;

    public function __construct(
        private RequestStack $requests,
        private EntityManagerInterface $em,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * Comptes valides, du plus récemment quitté au plus ancien ; les entrées caduques sont oubliées.
     *
     * @return list<array{key: string, user: AccountUser}>
     */
    public function all(): array
    {
        $entries = $this->entries();
        $accounts = [];
        foreach (array_keys($entries) as $key) {
            $user = $this->load($entries[$key]);
            if (!$user instanceof AccountUser) {
                unset($entries[$key]);
                continue;
            }
            $accounts[] = ['key' => $key, 'user' => $user];
        }
        if (\count($entries) !== \count($this->entries())) {
            $this->save($entries);
        }

        return $accounts;
    }

    /**
     * Compte gardé sous cette clé, s'il est toujours valide (sinon il est oublié).
     */
    public function find(string $key): ?AccountUser
    {
        $entry = $this->entries()[$key] ?? null;
        if (null === $entry) {
            return null;
        }
        $user = $this->load($entry);
        if (!$user instanceof AccountUser) {
            $this->forget($key);
        }

        return $user;
    }

    /**
     * La personne avait choisi « Rester connecté » sur ce compte quand elle l'a quitté.
     */
    public function remembered(string $key): bool
    {
        return $this->entries()[$key]['remember'] ?? false;
    }

    /**
     * Garde un compte que la personne quitte (connexion à un autre compte, ou bascule).
     */
    public function keep(AccountUser $user, bool $remember): void
    {
        $id = $this->idOf($user);
        $user = null === $id ? null : $this->em->find($user::class, $id);
        if (!$user instanceof AccountUser || null === ($print = $this->fingerprint($user))) {
            return;
        }
        $key = $this->keyOf($user);
        $entries = $this->entries();
        unset($entries[$key]);
        $entries = [$key => ['class' => $user::class, 'id' => (string) $id, 'print' => $print, 'remember' => $remember]] + $entries;
        $this->save(\array_slice($entries, 0, self::MAX, true));
    }

    /**
     * Oublie un compte (clé, ou compte devenu actif) ; rend le compte oublié s'il était encore valide.
     */
    public function forget(AccountUser|string $account): ?AccountUser
    {
        $key = \is_string($account) ? $account : $this->keyOf($account);
        $entries = $this->entries();
        if (!isset($entries[$key])) {
            return null;
        }
        $user = $this->load($entries[$key]);
        unset($entries[$key]);
        $this->save($entries);

        return $user;
    }

    public function keyOf(AccountUser $user): string
    {
        return substr(hash_hmac('sha256', $user::class.'|'.$this->idOf($user), $this->secret), 0, 20);
    }

    /**
     * @return array<string, array{class: string, id: string, print: string, remember: bool}>
     */
    private function entries(): array
    {
        $session = $this->requests->getMainRequest()?->hasSession() ? $this->requests->getSession() : null;
        $stored = $session?->get(self::SESSION);
        $entries = [];
        foreach (\is_array($stored) ? $stored : [] as $key => $entry) {
            if (\is_string($key) && \is_array($entry) && \is_string($entry['class'] ?? null) && \is_string($entry['id'] ?? null)
                && \is_string($entry['print'] ?? null) && \is_bool($entry['remember'] ?? null)) {
                $entries[$key] = ['class' => $entry['class'], 'id' => $entry['id'], 'print' => $entry['print'], 'remember' => $entry['remember']];
            }
        }

        return $entries;
    }

    /**
     * @param array<string, array{class: string, id: string, print: string, remember: bool}> $entries
     */
    private function save(array $entries): void
    {
        $session = $this->requests->getSession();
        if ([] === $entries) {
            $session->remove(self::SESSION);
        } else {
            $session->set(self::SESSION, $entries);
        }
    }

    /**
     * @param array{class: string, id: string, print: string, remember: bool} $entry
     */
    private function load(array $entry): ?AccountUser
    {
        if (!\in_array($entry['class'], [User::class, MastodonUser::class], true)) {
            return null;
        }
        $user = $this->em->find($entry['class'], $entry['id']);
        if (!$user instanceof AccountUser) {
            return null;
        }
        $print = $this->fingerprint($user);

        return null !== $print && hash_equals($entry['print'], $print) ? $user : null;
    }

    private function fingerprint(AccountUser $user): ?string
    {
        $secret = match (true) {
            $user instanceof User => $user->getPassword(),
            $user instanceof MastodonUser => $user->getTokenEncrypted(),
            default => null,
        };

        return null === $secret || '' === $secret ? null : hash_hmac('sha256', $secret, $this->secret);
    }

    private function idOf(AccountUser $user): ?string
    {
        return match (true) {
            $user instanceof User, $user instanceof MastodonUser => (string) $user->getId(),
            default => null,
        };
    }
}
