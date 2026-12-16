<?php

declare(strict_types=1);

namespace App\Core\Application\Post;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PurgeExpiredPostLinksHandler
{
    public function __construct(
        private PostLinks $links,
    ) {
    }

    public function __invoke(PurgeExpiredPostLinks $message): void
    {
        $this->links->purgeExpired();
    }
}
