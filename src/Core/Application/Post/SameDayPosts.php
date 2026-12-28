<?php

declare(strict_types=1);

namespace App\Core\Application\Post;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Post\CrosspostTarget;
use App\Core\Domain\Post\Post;
use App\Core\Infrastructure\Doctrine\PostRepository;

/**
 * Publications du même jour à regrouper en un carrousel (après un import, Facebook range souvent les photos d'une
 * sortie en plusieurs publications). Seules sont proposées celles qu'on peut fusionner sans rien perdre : sans
 * commentaire ni J'aime, jamais envoyées sur Instagram, de même visibilité (mêmes groupes) et de même état.
 */
final readonly class SameDayPosts
{
    public function __construct(
        private PostRepository $posts,
    ) {
    }

    /**
     * Jours à regrouper, du plus récent au plus ancien.
     *
     * @return list<SameDayGroup>
     */
    public function groupsOf(Account $account): array
    {
        $buckets = [];
        foreach ($this->posts->mergeFootprintsOf($account) as $row) {
            $key = $row['at']->format('Y-m-d').'|'.$row['visibility']->value.'|'.($row['archived'] ? 'a' : '-').'|'.implode(',', $row['groups']);
            $buckets[$key][] = $row;
        }
        $groups = [];
        foreach ($buckets as $rows) {
            if (\count($rows) < 2) {
                continue;
            }
            usort($rows, static fn (array $a, array $b): int => [$a['at'], $a['id']->toRfc4122()] <=> [$b['at'], $b['id']->toRfc4122()]);
            $groups[] = new SameDayGroup(
                $rows[0]['at']->setTime(0, 0),
                $rows[0]['visibility'],
                $rows[0]['archived'],
                array_column($rows, 'id'),
                array_sum(array_column($rows, 'media')),
            );
        }
        usort($groups, static fn (SameDayGroup $a, SameDayGroup $b): int => $b->day <=> $a->day);

        return $groups;
    }

    /**
     * Jour à regrouper auquel appartient une publication (null si aucune autre ne peut la rejoindre).
     */
    public function groupWith(Post $post): ?SameDayGroup
    {
        if (!self::isMergeable($post)) {
            return null;
        }

        return self::findIn($this->groupsOf($post->getAccount()), $post);
    }

    /**
     * @param list<SameDayGroup> $groups
     */
    public static function findIn(array $groups, Post $post): ?SameDayGroup
    {
        return array_find($groups, static fn (SameDayGroup $g): bool => array_any($g->posts, static fn (\Symfony\Component\Uid\Uuid $id): bool => $id->equals($post->getId())));
    }

    /**
     * Une publication peut-elle être fusionnée avec d'autres (ou en recevoir) sans rien perdre ?
     */
    public static function isMergeable(Post $post): bool
    {
        return !$post->isFederated() && !$post->isPending() && !$post->getMedia()->isEmpty()
            && 0 === $post->getLikesCount() && 0 === $post->getCommentsCount()
            && !$post->wantsCrosspost(CrosspostTarget::Instagram);
    }

    /**
     * Clé de regroupement : jour, visibilité, groupes et état (archivée ou non).
     */
    public static function keyOf(Post $post): string
    {
        $at = $post->getOriginalCreatedAt() ?? $post->getPublishedAt();
        $groups = array_map(static fn (\App\Core\Domain\Social\AudienceGroup $g): string => $g->getId()->toRfc4122(), $post->getAudienceGroups());
        sort($groups);

        return $at->format('Y-m-d').'|'.$post->getVisibility()->value.'|'.($post->isArchived() ? 'a' : '-').'|'.implode(',', $groups);
    }

    /**
     * Légende proposée : les légendes distinctes, dans l'ordre, séparées par une ligne vide.
     *
     * @param list<string> $captions
     */
    public static function joinCaptions(array $captions): string
    {
        $kept = [];
        foreach ($captions as $caption) {
            $caption = trim($caption);
            if ('' !== $caption && !\in_array($caption, $kept, true)) {
                $kept[] = $caption;
            }
        }

        return implode("\n\n", $kept);
    }
}
