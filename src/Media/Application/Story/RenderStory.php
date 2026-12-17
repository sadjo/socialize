<?php

declare(strict_types=1);

namespace App\Media\Application\Story;

/**
 * Message Messenger : fabriquer le rendu « à plat » d'une story (textes et musique incrustés), puis l'annoncer.
 */
final readonly class RenderStory
{
    public function __construct(
        public string $storyId,
    ) {
    }
}
