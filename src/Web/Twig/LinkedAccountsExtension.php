<?php

declare(strict_types=1);

namespace App\Web\Twig;

use App\Core\Domain\Account\Account;
use App\Web\Security\LinkedAccounts;
use Twig\Attribute\AsTwigFunction;

/**
 * Autres comptes connectés, pour le menu « Changer de compte ».
 */
final readonly class LinkedAccountsExtension
{
    public function __construct(
        private LinkedAccounts $accounts,
    ) {
    }

    /**
     * @return list<array{key: string, account: Account}>
     */
    #[AsTwigFunction('linked_accounts')]
    public function linkedAccounts(): array
    {
        return array_map(static fn (array $linked): array => ['key' => $linked['key'], 'account' => $linked['user']->getAccount()], $this->accounts->all());
    }
}
