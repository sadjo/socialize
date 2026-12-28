<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Core\Application\Post\SameDayPosts;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Post\Post;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Un jour regroupé en tâche de fond. Publications changées entre-temps (commentaire reçu, supprimée…) : le jour est
 * laissé tel quel, il reste proposé sur l'écran de regroupement.
 */
#[AsMessageHandler]
final readonly class MergePostsHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private PostMerger $merger,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(MergePosts $message): void
    {
        $account = $this->em->find(Account::class, Uuid::fromString($message->accountId));
        if (!$account instanceof Account) {
            return;
        }
        $posts = array_values(array_filter(array_map(fn (string $id): ?Post => $this->em->find(Post::class, Uuid::fromString($id)), $message->postIds)));
        if (\count($posts) < 2) {
            return;
        }
        usort($posts, static fn (Post $a, Post $b): int => [$a->getOriginalCreatedAt() ?? $a->getPublishedAt(), $a->getId()->toRfc4122()] <=> [$b->getOriginalCreatedAt() ?? $b->getPublishedAt(), $b->getId()->toRfc4122()]);
        try {
            $this->merger->merge($account, $posts, SameDayPosts::joinCaptions(array_map(static fn (Post $p): string => $p->getCaption(), $posts)));
        } catch (MediaProcessingException $e) {
            $this->logger->info('Regroupement laissé de côté', ['account' => $message->accountId, 'reason' => $e->getMessage()]);
        } finally {
            $this->em->clear();
        }
    }
}
