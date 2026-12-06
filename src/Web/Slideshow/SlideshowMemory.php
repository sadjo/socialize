<?php

declare(strict_types=1);

namespace App\Web\Slideshow;

use App\Core\Domain\Account\Account;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Derniers réglages de diaporama lancés par un compte (période, filtres, publications cochées, musique…), gardés en
 * session : en quittant le lecteur, l'écran de réglage revient tel qu'il était au lancement. Un diaporama enregistré a
 * sa propre mémoire ($scope : son identifiant public) ; sans $scope, celle de l'écran « Nouveau diaporama ».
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
    public function remember(Account $account, array $values, ?string $scope = null): void
    {
        $this->requests->getSession()->set($this->key($account, $scope), $values);
    }

    /** Oublie les derniers réglages lancés (après l'enregistrement du diaporama). */
    public function forget(Account $account, ?string $scope = null): void
    {
        $this->requests->getSession()->remove($this->key($account, $scope));
    }

    /**
     * @return array<string, mixed>|null données du formulaire SlideshowType, ou null si rien n'a encore été lancé
     */
    public function recall(Account $account, ?string $scope = null): ?array
    {
        /** @var array<string, mixed>|null $values */
        $values = $this->requests->getSession()->get($this->key($account, $scope));

        return \is_array($values) ? $values : null;
    }

    /**
     * Publications cochées au dernier lancement, ou null si rien n'a encore été lancé (toutes cochées).
     *
     * @return list<string>|null
     */
    public function selection(Account $account, ?string $scope = null): ?array
    {
        $values = $this->recall($account, $scope);

        return null === $values ? null : SlideshowSettings::postIds($values['posts'] ?? null);
    }

    private function key(Account $account, ?string $scope): string
    {
        return self::KEY.$account->getId()->toRfc4122().(null === $scope ? '' : '.'.$scope);
    }
}
