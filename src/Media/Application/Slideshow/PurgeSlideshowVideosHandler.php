<?php

declare(strict_types=1);

namespace App\Media\Application\Slideshow;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PurgeSlideshowVideosHandler
{
    public function __construct(
        private SlideshowVideos $videos,
    ) {
    }

    public function __invoke(PurgeSlideshowVideos $message): void
    {
        $this->videos->purge();
    }
}
