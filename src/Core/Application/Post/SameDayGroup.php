<?php

declare(strict_types=1);

namespace App\Core\Application\Post;

use App\Core\Domain\Post\Visibility;
use Symfony\Component\Uid\Uuid;

/**
 * Publications d'un même jour, de même visibilité et de même état, qui peuvent former un seul carrousel.
 */
final readonly class SameDayGroup
{
    /**
     * @param list<Uuid> $posts publications, de la plus ancienne à la plus récente
     */
    public function __construct(
        public \DateTimeImmutable $day,
        public Visibility $visibility,
        public bool $archived,
        public array $posts,
        public int $media,
    ) {
    }

    /**
     * Identifiants publics, pour l'adresse de l'écran de regroupement.
     */
    public function key(): string
    {
        return implode(',', array_map(static fn (Uuid $id): string => $id->toBase58(), $this->posts));
    }

    public function fits(): bool
    {
        return $this->media <= \App\Core\Domain\Post\Post::MAX_MEDIA;
    }
}
