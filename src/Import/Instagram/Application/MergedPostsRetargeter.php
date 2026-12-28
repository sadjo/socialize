<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application;

use App\Core\Domain\Event\PostsMerged;
use App\Import\Instagram\Infrastructure\Doctrine\ImportItemRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Publications importées regroupées après coup : le détail de l'import mène à la publication qui les réunit.
 */
#[AsEventListener]
final readonly class MergedPostsRetargeter
{
    public function __construct(
        private ImportItemRepository $items,
    ) {
    }

    public function __invoke(PostsMerged $event): void
    {
        $this->items->retarget($event->removed, $event->post->getId());
    }
}
