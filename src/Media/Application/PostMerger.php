<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Core\Application\Post\SameDayPosts;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Event\PostsMerged;
use App\Core\Domain\Event\PostUpdated;
use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Post\Post;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Regroupe des publications du même jour en un seul carrousel : la plus ancienne reçoit, dans l'ordre, les médias
 * des autres et la légende choisie ; les autres sont supprimées (et retirées du fédivers). Les fichiers des médias
 * ne bougent pas : seul leur rattachement change.
 */
final readonly class PostMerger
{
    public function __construct(
        private EntityManagerInterface $em,
        private PostComposer $composer,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<Post> $posts au moins deux publications du compte, du même jour, de même visibilité et de même état
     *
     * @return Post la publication qui regroupe tout
     *
     * @throws MediaProcessingException regroupement impossible
     */
    public function merge(Account $owner, array $posts, string $caption): Post
    {
        if (\count($posts) < 2) {
            throw new MediaProcessingException('Choisissez au moins deux publications à regrouper.');
        }
        $key = SameDayPosts::keyOf($posts[0]);
        $media = 0;
        foreach ($posts as $post) {
            if (!$post->isOwnedBy($owner) || !SameDayPosts::isMergeable($post) || SameDayPosts::keyOf($post) !== $key) {
                throw new MediaProcessingException('Ces publications ne peuvent pas être regroupées : elles doivent être du même jour, de même visibilité, sans commentaire ni J’aime, et jamais envoyées sur Instagram.');
            }
            $media += $post->getMedia()->count();
        }
        if ($media > Post::MAX_MEDIA) {
            throw new MediaProcessingException(\sprintf('Une publication contient au plus %d médias : retirez des publications du regroupement.', Post::MAX_MEDIA));
        }
        if (mb_strlen(trim($caption)) > Post::MAX_CAPTION_LENGTH) {
            throw new MediaProcessingException(\sprintf('La légende dépasse %d caractères.', Post::MAX_CAPTION_LENGTH));
        }

        usort($posts, static fn (Post $a, Post $b): int => [$a->getOriginalCreatedAt() ?? $a->getPublishedAt(), $a->getId()->toRfc4122()] <=> [$b->getOriginalCreatedAt() ?? $b->getPublishedAt(), $b->getId()->toRfc4122()]);
        $targetId = $posts[0]->getId();
        $removed = array_map(static fn (Post $p): Uuid => $p->getId(), \array_slice($posts, 1));

        // Rattachement direct (sans passer par les collections, dont orphanRemoval supprimerait les médias).
        $position = 0;
        foreach ($posts as $post) {
            $own = $post->getMedia()->toArray();
            usort($own, static fn (MediaAttachment $a, MediaAttachment $b): int => $a->getPosition() <=> $b->getPosition());
            foreach ($own as $m) {
                $this->em->createQueryBuilder()
                    ->update(MediaAttachment::class, 'm')
                    ->set('m.post', ':post')
                    ->set('m.position', ':position')
                    ->where('m.id = :id')
                    ->setParameter('post', $targetId, UuidType::NAME)
                    ->setParameter('position', $position++)
                    ->setParameter('id', $m->getId(), UuidType::NAME)
                    ->getQuery()
                    ->execute();
            }
        }
        $this->em->clear();

        // Les publications vidées sont supprimées comme par leur auteur (retrait du fédivers) ; plus aucun fichier à elles.
        foreach ($removed as $id) {
            $post = $this->em->find(Post::class, $id);
            if ($post instanceof Post) {
                $this->composer->delete($post);
            }
        }

        $target = $this->em->find(Post::class, $targetId) ?? throw new MediaProcessingException('Publication introuvable.');
        $previousVisibility = $target->getVisibility();
        $previousAudience = $target->getAudienceMembers();
        $target->edit($caption, $target->getVisibility(), $target->getContentWarning(), $target->getLocation(), $this->clock->now());
        $this->em->flush();
        $this->events->dispatch(new PostUpdated($target, $previousVisibility, $previousAudience));
        $this->events->dispatch(new PostsMerged($target, $removed));

        return $target;
    }
}
