<?php

declare(strict_types=1);

namespace App\Core\Application\Slideshow;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Event\SlideshowShared;
use App\Core\Domain\Event\SlideshowUnsharing;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Slideshow\SlideshowShare;
use App\Core\Infrastructure\Doctrine\SlideshowRepository;
use App\Core\Infrastructure\Doctrine\SlideshowShareRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Diaporamas enregistrés : création, modification, suppression, et partage avec des comptes d'ici ou du fédivers.
 */
final readonly class Slideshows
{
    public function __construct(
        private SlideshowRepository $slideshows,
        private SlideshowShareRepository $shares,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * @param array<string, mixed> $settings réglages de l'écran de réglage, prêts à être enregistrés
     *
     * @throws \DomainException
     */
    public function create(Account $owner, string $title, array $settings): Slideshow
    {
        if ($this->slideshows->countOwnedBy($owner) >= Slideshow::MAX_PER_ACCOUNT) {
            throw new \DomainException(\sprintf('Vous avez déjà %d diaporamas : supprimez-en un avant d’en enregistrer un autre.', Slideshow::MAX_PER_ACCOUNT));
        }
        $this->assertFreeTitle($owner, $title, null);
        $slideshow = new Slideshow($owner, $title, $settings, $this->clock->now());
        $this->em->persist($slideshow);
        $this->em->flush();

        return $slideshow;
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @throws \DomainException
     */
    public function update(Slideshow $slideshow, string $title, array $settings): void
    {
        $this->assertFreeTitle($slideshow->getOwner(), $title, $slideshow);
        $slideshow->change($title, $settings, $this->clock->now());
        $this->em->flush();
    }

    /**
     * Supprime le diaporama et ses partages (les comptes du fédivers voient leur message retiré).
     */
    public function delete(Slideshow $slideshow): void
    {
        foreach ($this->shares->of($slideshow) as $share) {
            $this->events->dispatch(new SlideshowUnsharing($share));
            $this->em->remove($share);
        }
        $this->em->remove($slideshow);
        $this->em->flush();
    }

    /**
     * Partage chaque diaporama avec chaque compte (déjà partagé, rien ne change). Tout est vérifié avant le premier
     * partage : un compte refusé (le sien) ou un diaporama plein, et rien n'est partagé.
     *
     * @param list<Slideshow> $slideshows
     * @param list<Account>   $recipients
     *
     * @return list<SlideshowShare> partages créés
     *
     * @throws \DomainException
     */
    public function shareAll(array $slideshows, array $recipients): array
    {
        $pending = [];
        foreach ($slideshows as $slideshow) {
            $count = $this->shares->countOf($slideshow);
            foreach ($recipients as $recipient) {
                if ($slideshow->isOwnedBy($recipient)) {
                    throw new \DomainException(\count($slideshows) > 1 ? 'Ces diaporamas sont déjà les vôtres : retirez votre propre compte de la liste.' : 'Ce diaporama est déjà le vôtre.');
                }
                if ($this->shares->findFor($slideshow, $recipient) instanceof SlideshowShare) {
                    continue;
                }
                if (++$count > SlideshowShare::MAX_PER_SLIDESHOW) {
                    throw new \DomainException(\sprintf('Le diaporama « %s » ne peut pas être partagé avec plus de %d comptes.', $slideshow->getTitle(), SlideshowShare::MAX_PER_SLIDESHOW));
                }
                $pending[] = [$slideshow, $recipient];
            }
        }
        $now = $this->clock->now();
        $created = [];
        foreach ($pending as [$slideshow, $recipient]) {
            $share = new SlideshowShare($slideshow, $recipient, $now);
            $this->em->persist($share);
            $created[] = $share;
        }
        $this->em->flush();
        foreach ($created as $share) {
            $this->events->dispatch(new SlideshowShared($share));
        }

        return $created;
    }

    public function unshare(SlideshowShare $share): void
    {
        $this->events->dispatch(new SlideshowUnsharing($share));
        $this->em->remove($share);
        $this->em->flush();
    }

    /**
     * L'écran Diaporamas existe pour ce compte : il a enregistré un diaporama, ou on lui en a partagé un.
     */
    public function hasAny(Account $account): bool
    {
        return $this->slideshows->countOwnedBy($account) > 0 || $this->shares->countReceivedBy($account) > 0;
    }

    /**
     * Le compte peut regarder le diaporama : c'est le sien, ou il lui a été partagé.
     */
    public function canView(Slideshow $slideshow, ?Account $account): bool
    {
        return $account instanceof Account && ($slideshow->isOwnedBy($account) || $this->shares->findFor($slideshow, $account) instanceof SlideshowShare);
    }

    /**
     * Un titre par diaporama du compte : évite les doublons (enregistrement envoyé deux fois, même diaporama recréé).
     *
     * @throws \DomainException
     */
    private function assertFreeTitle(Account $owner, string $title, ?Slideshow $self): void
    {
        $taken = $this->slideshows->findOwnedTitled($owner, Slideshow::cleanTitle($title));
        if ($taken instanceof Slideshow && !$taken->getId()->equals($self?->getId())) {
            throw new \DomainException(\sprintf('Vous avez déjà un diaporama « %s » : choisissez un autre titre, ou modifiez celui-là depuis l’écran Diaporamas.', $taken->getTitle()));
        }
    }
}
