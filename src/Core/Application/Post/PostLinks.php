<?php

declare(strict_types=1);

namespace App\Core\Application\Post;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\PostLink;
use App\Core\Infrastructure\Doctrine\PostLinkRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Liens secrets vers une publication, avec expiration : création par son autrice ou son auteur, révocation, ouverture
 * par une personne sans compte (visite comptée), purge des liens expirés.
 */
final readonly class PostLinks
{
    public function __construct(
        private PostLinkRepository $links,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Une publication se partage par lien si elle est de ce compte, publiée ici, et ni en attente ni archivée.
     */
    public function canShare(Post $post, ?Account $account): bool
    {
        return $post->isOwnedBy($account) && !$post->isFederated() && !$post->isPending() && !$post->isArchived();
    }

    /**
     * @throws \DomainException
     */
    public function create(Post $post, Account $owner, int $days): PostLink
    {
        if (!$this->canShare($post, $owner)) {
            throw new \DomainException('Cette publication ne peut pas être partagée par lien.');
        }
        $now = $this->clock->now();
        if ($this->links->countActiveFor($post, $now) >= PostLink::MAX_PER_POST) {
            throw new \DomainException(\sprintf('Cette publication a déjà %d liens actifs : révoquez-en un avant d’en créer un autre.', PostLink::MAX_PER_POST));
        }
        $link = new PostLink($post, $days, $now);
        $this->em->persist($link);
        $this->em->flush();

        return $link;
    }

    public function revoke(PostLink $link): void
    {
        $this->em->remove($link);
        $this->em->flush();
    }

    /**
     * @return list<PostLink>
     */
    public function activeFor(Post $post): array
    {
        return $this->links->activeFor($post, $this->clock->now());
    }

    /**
     * Lien ouvert par cette clé (null : inconnu, expiré, ou publication qui ne se montre plus).
     */
    public function find(string $key): ?PostLink
    {
        return $this->links->findOpen($key, $this->clock->now());
    }

    /**
     * Compte une visite, sauf celle de l'autrice ou de l'auteur.
     */
    public function visit(PostLink $link, ?Account $viewer): void
    {
        if ($link->getPost()->isOwnedBy($viewer)) {
            return;
        }
        $link->recordView($this->clock->now());
        $this->em->flush();
    }

    public function purgeExpired(): int
    {
        return $this->links->deleteExpired($this->clock->now());
    }
}
