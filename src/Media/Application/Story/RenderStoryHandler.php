<?php

declare(strict_types=1);

namespace App\Media\Application\Story;

use App\Core\Domain\Event\StoryPublished;
use App\Core\Infrastructure\Doctrine\StoryRepository;
use App\Media\Application\MediaProcessingException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Fabrique le rendu « à plat » d'une story, puis l'annonce (notifications, Instagram). Un échec n'empêche pas
 * l'annonce : la story part alors sans ses textes ni sa musique incrustés.
 */
#[AsMessageHandler]
final readonly class RenderStoryHandler
{
    public function __construct(
        private StoryRepository $stories,
        private StoryRenderer $renderer,
        private EntityManagerInterface $em,
        private EventDispatcherInterface $events,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RenderStory $message): void
    {
        $story = $this->stories->find(Uuid::fromString($message->storyId));
        if (null === $story) {
            return;
        }
        try {
            $this->renderer->render($story);
            $this->em->flush();
        } catch (MediaProcessingException $e) {
            $this->logger->warning('Échec du rendu de la story', ['story' => $message->storyId, 'exception' => $e]);
        }
        $this->events->dispatch(new StoryPublished($story));
    }
}
