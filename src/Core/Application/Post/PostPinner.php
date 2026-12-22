<?php

declare(strict_types=1);

namespace App\Core\Application\Post;

use App\Core\Domain\Post\Post;
use App\Core\Infrastructure\Doctrine\PostRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Publications épinglées en tête du profil, comme sur Instagram : trois au plus par compte, la dernière épinglée
 * devant les autres.
 */
final readonly class PostPinner
{
    public const int MAX_PINNED = 3;

    public function __construct(
        private EntityManagerInterface $em,
        private PostRepository $posts,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws \DomainException publication non épinglable, ou déjà trois publications épinglées
     */
    public function pin(Post $post): void
    {
        if ($post->isPinned()) {
            return;
        }
        if ($this->posts->countPinned($post->getAccount()) >= self::MAX_PINNED) {
            throw new \DomainException('Trois publications sont déjà épinglées sur votre profil : retirez-en une avant d’en épingler une autre.');
        }
        $post->pin($this->clock->now());
        $this->em->flush();
    }

    public function unpin(Post $post): void
    {
        if (!$post->isPinned()) {
            return;
        }
        $post->unpin();
        $this->em->flush();
    }
}
