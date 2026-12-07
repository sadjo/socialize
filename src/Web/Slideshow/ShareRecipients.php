<?php

declare(strict_types=1);

namespace App\Web\Slideshow;

use App\Core\Domain\Account\Account;
use App\Core\Infrastructure\Doctrine\AccountRepository;
use App\Federation\Application\RemoteAccounts;
use App\Federation\Infrastructure\FederationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Comptes avec qui partager un diaporama, tapés dans un champ : « @nom » (d'ici) ou « @nom@serveur » (d'ici ou du
 * fédivers, trouvé par WebFinger), séparés par des espaces ou des virgules.
 */
final readonly class ShareRecipients
{
    /** Comptes au plus dans un même champ. */
    public const int MAX = 20;

    public function __construct(
        private AccountRepository $accounts,
        private RemoteAccounts $remote,
        #[Autowire(param: 'app.local_domain')]
        private string $localDomain,
    ) {
    }

    /**
     * Comptes désignés, sans doublon, dans l'ordre de saisie ; le premier introuvable arrête tout (rien n'est partagé).
     *
     * @return list<Account>
     *
     * @throws \DomainException
     */
    public function resolve(string $handles): array
    {
        $list = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', trim($handles)) ?: [], static fn (string $handle): bool => '' !== $handle)));
        if (\count($list) > self::MAX) {
            throw new \DomainException(\sprintf('Indiquez au plus %d comptes à la fois.', self::MAX));
        }
        $recipients = [];
        foreach ($list as $handle) {
            $account = $this->one($handle);
            $recipients[$account->getId()->toRfc4122()] = $account;
        }

        return array_values($recipients);
    }

    /**
     * @throws \DomainException
     */
    public function one(string $handle): Account
    {
        $handle = ltrim(trim($handle), '@');
        if (preg_match('/^([A-Za-z0-9_.\-]+)@([a-z0-9\-]+(?:\.[a-z0-9\-]+)+(?::\d+)?)$/i', $handle, $m)) {
            if (mb_strtolower($m[2]) === mb_strtolower($this->localDomain)) {
                return $this->accounts->findLocal($m[1]) ?? throw new \DomainException(\sprintf('Le compte @%s n’existe pas sur cette instance.', $m[1]));
            }
            try {
                return $this->remote->byHandle($m[1], $m[2]);
            } catch (FederationException) {
                throw new \DomainException(\sprintf('Le compte @%s@%s est introuvable, ou son serveur ne répond pas.', $m[1], $m[2]));
            }
        }
        if (preg_match('/^[A-Za-z0-9_.\-]+$/', $handle)) {
            return $this->accounts->findLocal($handle) ?? throw new \DomainException(\sprintf('Le compte @%s n’existe pas sur cette instance. Pour un compte du fédivers, indiquez son adresse complète (@nom@serveur).', $handle));
        }

        throw new \DomainException('Indiquez un compte sous la forme @nom ou @nom@serveur.');
    }
}
