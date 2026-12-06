<?php

declare(strict_types=1);

namespace App\Web\Slideshow;

use App\Core\Domain\Account\Account;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Derniers réglages de diaporama lancés par un compte (période, filtres, publications cochées, musique…), gardés en
 * session : en quittant le lecteur, l'écran de réglage revient tel qu'il était au lancement.
 */
final readonly class SlideshowMemory
{
    private const string KEY = 'slideshow.settings.';

    public function __construct(
        private RequestStack $requests,
    ) {
    }

    /**
     * @param array<string, mixed> $values données du formulaire SlideshowType
     */
    public function remember(Account $account, array $values): void
    {
        $this->requests->getSession()->set(self::KEY.$account->getId()->toRfc4122(), $values);
    }

    /**
     * @return array<string, mixed>|null données du formulaire SlideshowType, ou null si rien n'a encore été lancé
     */
    public function recall(Account $account): ?array
    {
        /** @var array<string, mixed>|null $values */
        $values = $this->requests->getSession()->get(self::KEY.$account->getId()->toRfc4122());

        return \is_array($values) ? $values : null;
    }

    /**
     * Publications cochées au dernier lancement, ou null si rien n'a encore été lancé (toutes cochées).
     *
     * @return list<string>|null
     */
    public function selection(Account $account): ?array
    {
        $values = $this->recall($account);

        return null === $values ? null : SlideshowSettings::postIds($values['posts'] ?? null);
    }
}
