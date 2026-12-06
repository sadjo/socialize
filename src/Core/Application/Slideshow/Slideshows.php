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
     * Partage le diaporama avec un compte ; déjà partagé, rien ne change.
     *
     * @throws \DomainException
     */
    public function share(Slideshow $slideshow, Account $recipient): SlideshowShare
    {
        $existing = $this->shares->findFor($slideshow, $recipient);
        if ($existing instanceof SlideshowShare) {
            return $existing;
        }
        if ($this->shares->countOf($slideshow) >= SlideshowShare::MAX_PER_SLIDESHOW) {
            throw new \DomainException(\sprintf('Ce diaporama est déjà partagé avec %d comptes.', SlideshowShare::MAX_PER_SLIDESHOW));
        }
        $share = new SlideshowShare($slideshow, $recipient, $this->clock->now());
        $this->em->persist($share);
        $this->em->flush();
        $this->events->dispatch(new SlideshowShared($share));

        return $share;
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
}
