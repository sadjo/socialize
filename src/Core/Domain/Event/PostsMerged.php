<?php

declare(strict_types=1);

namespace App\Core\Domain\Event;

use App\Core\Domain\Post\Post;
use Symfony\Component\Uid\Uuid;

/**
 * Des publications ont été regroupées en une seule : leurs médias ont rejoint $post, elles ont été supprimées.
 */
final readonly class PostsMerged
{
    /**
     * @param list<Uuid> $removed publications supprimées
     */
    public function __construct(
        public Post $post,
        public array $removed,
    ) {
    }
}
