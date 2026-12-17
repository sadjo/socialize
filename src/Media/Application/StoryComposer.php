<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Event\StoryPublished;
use App\Core\Domain\Music\MusicChoice;
use App\Core\Domain\Post\CrosspostTarget;
use App\Core\Domain\Post\Visibility;
use App\Core\Domain\Social\AudienceGroup;
use App\Core\Domain\Story\Story;
use App\Core\Domain\Story\StoryFilter;
use App\Core\Domain\Story\StoryLayers;
use App\Media\Application\Story\RenderStory;
use App\Media\Application\Story\StoryRenderer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Publie des stories : un fichier envoyé donne une story.
 */
final readonly class StoryComposer
{
    public function __construct(
        private EntityManagerInterface $em,
        private MediaIngestor $ingestor,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
        private StoryRenderer $renderer,
    ) {
    }

    /**
     * @param list<File>            $files
     * @param MusicChoice|null      $music          musique de chaque story publiée
     * @param list<AudienceGroup>   $audienceGroups groupes d'abonnés (public « Groupes »)
     * @param list<CrosspostTarget> $crosspost      réseaux où envoyer aussi chaque story (Instagram…)
     * @param list<StoryLayers>     $layers         textes posés sur chaque story, dans l'ordre des fichiers
     * @param array<int, File>      $overlays       ces textes rastérisés (PNG 1080×1920), par position du fichier
     * @param int                   $videoVolume    son d'une vidéo sous la musique, en %
     * @param list<StoryFilter>     $filters        filtre de chaque story, dans l'ordre des fichiers
     *
     * @return list<Story>
     */
    public function publish(Account $author, array $files, ?string $text = null, Visibility $audience = Visibility::Public, ?MusicChoice $music = null, array $audienceGroups = [], array $crosspost = [], array $layers = [], array $overlays = [], int $videoVolume = 0, array $filters = []): array
    {
        if ([] === $files) {
            throw new MediaProcessingException('Ajoutez au moins une photo ou une vidéo.');
        }
        if (\count($files) > Story::MAX_PER_UPLOAD) {
            throw new MediaProcessingException(\sprintf('Vous pouvez publier %d stories à la fois au plus.', Story::MAX_PER_UPLOAD));
        }

        $now = $this->clock->now();
        $stories = [];
        try {
            foreach ($files as $i => $file) {
                // Le texte va sur la première story ; chaque story suivante a une seconde de plus pour garder l'ordre.
                $story = new Story($author, $now->modify(\sprintf('+%d seconds', $i)), 0 === $i ? $text : null, $audience);
                $story->chooseMusic($music, $videoVolume);
                $story->applyFilter($filters[$i] ?? StoryFilter::Original);
                $story->restrictTo($audienceGroups);
                $story->requestCrosspost($crosspost);
                $media = $this->ingestor->attach($story, $file, null, 0);
                $stories[] = $story;
                if (isset($layers[$i]) && !$layers[$i]->isEmpty()) {
                    // Images des stickers copiées sur l'instance, puis textes et stickers posés sur la story.
                    $story->decorate($this->renderer->storeStickers($media, $layers[$i]));
                    if (isset($overlays[$i])) {
                        $this->renderer->storeOverlay($media, $overlays[$i]);
                    }
                }
            }
        } catch (MediaProcessingException $e) {
            foreach ($stories as $story) {
                if ($story->getMedia() instanceof \App\Core\Domain\Media\MediaAttachment) {
                    $this->ingestor->delete($story->getMedia());
                }
            }
            throw $e;
        }

        foreach ($stories as $story) {
            $this->em->persist($story);
        }
        $this->em->flush();

        foreach ($stories as $story) {
            $media = $story->getMedia();
            if ($media instanceof \App\Core\Domain\Media\MediaAttachment && $media->isVideo()) {
                $this->bus->dispatch(new ProcessVideo($media->getId()->toRfc4122()));
            } elseif ($this->renderer->needed($story)) {
                // Textes ou musique : la story est annoncée une fois son rendu pour le partage fait (RenderStoryHandler).
                $this->bus->dispatch(new RenderStory($story->getId()->toRfc4122()));
            } else {
                // Avec une vidéo, la story est annoncée une fois la vidéo prête (ProcessVideoHandler).
                $this->events->dispatch(new StoryPublished($story));
            }
        }

        return $stories;
    }

    public function delete(Story $story): void
    {
        $media = $story->getMedia();
        $this->em->remove($story);
        $this->em->flush();

        if ($media instanceof \App\Core\Domain\Media\MediaAttachment) {
            $this->ingestor->delete($media);
        }
    }
}
