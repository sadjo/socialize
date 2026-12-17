<?php

declare(strict_types=1);

namespace App\Media\Application\Story;

use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Music\MusicTrack;
use App\Core\Domain\Story\Story;
use App\Core\Domain\Story\StoryLayers;
use App\Core\Domain\Story\StorySticker;
use App\Media\Application\MediaProcessingException;
use App\Media\Infrastructure\StoryCompositor;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Rendu « à plat » des stories pour le partage et Instagram : range le calque des textes envoyé par l'éditeur,
 * puis fabrique la copie finale (dérivé « story ») avec les textes et la musique incrustés.
 */
final readonly class StoryRenderer
{
    /** Durée d'une story photo avec musique (comme dans la visionneuse), en secondes. */
    public const float PHOTO_WITH_MUSIC = 15.0;

    public function __construct(
        private FilesystemOperator $derivativesStorage,
        private StoryCompositor $compositor,
        private StickerLibrary $stickers,
        private LoggerInterface $logger,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * Copie sur l'instance les images des stickers (bibliothèques libres), avec les copies du média ; une image
     * introuvable est retirée de la story.
     */
    public function storeStickers(MediaAttachment $media, StoryLayers $layers): StoryLayers
    {
        $count = 0;
        foreach ($layers->layers as $index => $layer) {
            if (!$layer instanceof StorySticker || !$layer->needsFile()) {
                continue;
            }
            try {
                $file = $this->stickers->file((string) $layer->source, (string) $layer->ref);
                $name = MediaAttachment::DERIVATIVE_STICKER.$count++;
                $path = $this->path($media, $name, $file->extension());
                $this->derivativesStorage->write($path, $file->bytes);
                $media->addDerivatives([$name => $path]);
                $layers = $layers->replace($index, $layer->stored($path, $file->credit, $file->height / max(1, $file->width), $file->animated));
            } catch (StickerUnavailable|FilesystemException $e) {
                $this->logger->warning('Sticker non copié', ['source' => $layer->source, 'ref' => $layer->ref, 'exception' => $e]);
            }
        }

        return $layers->withoutMissingFiles();
    }

    /**
     * Range le calque des textes (PNG transparent rastérisé par le navigateur) avec les copies du média.
     *
     * @throws MediaProcessingException
     */
    public function storeOverlay(MediaAttachment $media, File $file): void
    {
        $bytes = $this->compositor->overlay((string) file_get_contents($file->getPathname()));
        $path = $this->path($media, MediaAttachment::DERIVATIVE_OVERLAY, 'png');
        try {
            $this->derivativesStorage->write($path, $bytes);
        } catch (FilesystemException $e) {
            throw new MediaProcessingException('Les textes de la story n’ont pas pu être enregistrés.', $e->getCode(), previous: $e);
        }
        $media->addDerivatives([MediaAttachment::DERIVATIVE_OVERLAY => $path]);
    }

    /**
     * Faut-il une copie finale, différente du média lui-même ? Oui avec des textes ou une musique.
     */
    public function needed(Story $story): bool
    {
        return null !== $story->getMedia()?->getDerivative(MediaAttachment::DERIVATIVE_OVERLAY)
            || $story->getMusic() instanceof MusicTrack
            || !$story->getFilter()->isOriginal()
            || [] !== array_filter($story->getLayers()->stickers(), static fn (StorySticker $s): bool => $s->animated);
    }

    /**
     * Fabrique la copie finale d'une story dont le média est prêt.
     *
     * @throws MediaProcessingException
     */
    public function render(Story $story): void
    {
        $media = $story->getMedia();
        if (!$media instanceof MediaAttachment || !$media->isReady()) {
            throw new MediaProcessingException('Le média de la story n’est pas prêt.');
        }
        $dir = sys_get_temp_dir().'/story-'.$story->getPublicId();
        $this->filesystem->mkdir($dir);
        try {
            $overlay = $this->local($media->getDerivative(MediaAttachment::DERIVATIVE_OVERLAY), $dir.'/overlay.png');
            $track = $story->getMusic();
            $music = $track instanceof MusicTrack ? ['path' => (string) $this->local($track->getPath(), $dir.'/music.m4a'), 'start' => $story->getMusicStart()] : null;
            $filter = $story->getFilter()->isOriginal() ? null : $story->getFilter()->transform();
            // GIF animés : incrustés par le serveur (le calque du navigateur n'en garde qu'une image).
            $animated = [];
            foreach ($story->getLayers()->stickers() as $i => $sticker) {
                if ($sticker->animated && null !== $sticker->path) {
                    $animated[] = ['file' => (string) $this->local($sticker->path, \sprintf('%s/sticker-%d.gif', $dir, $i)), 'x' => $sticker->x, 'y' => $sticker->y, 'size' => $sticker->size, 'rotation' => $sticker->rotation];
                }
            }

            if ($media->isVideo()) {
                $input = (string) $this->local($media->getDerivative(MediaAttachment::DERIVATIVE_VIDEO), $dir.'/input.mp4');
                $output = $dir.'/story.mp4';
                $this->compositor->video($input, $overlay, $music, $media->getDuration() ?? 0.0, $story->getVideoVolume(), false !== $media->hasAudio(), $output, $filter, $animated);
            } else {
                $input = (string) $this->local($media->getDerivative(MediaAttachment::DERIVATIVE_LARGE), $dir.'/input.webp');
                $output = $dir.'/story.jpg';
                // Avec musique, les GIF animés sont incrustés dans la vidéo, pas dans l'image fixe.
                $this->compositor->still($input, $overlay, $output, $filter, null === $music ? $animated : []);
                if (null !== $music) {
                    $still = $output;
                    $output = $dir.'/story.mp4';
                    $this->compositor->stillWithMusic($still, $music, self::PHOTO_WITH_MUSIC, $output, $animated);
                }
            }

            $path = $this->path($media, MediaAttachment::DERIVATIVE_STORY, pathinfo($output, \PATHINFO_EXTENSION));
            $stream = fopen($output, 'r') ?: throw new MediaProcessingException('Rendu de la story introuvable.');
            try {
                $previous = $media->getDerivative(MediaAttachment::DERIVATIVE_STORY);
                if (null !== $previous && $previous !== $path) {
                    $this->derivativesStorage->delete($previous);
                }
                $this->derivativesStorage->writeStream($path, $stream);
            } finally {
                if (\is_resource($stream)) {
                    fclose($stream);
                }
            }
            $media->addDerivatives([MediaAttachment::DERIVATIVE_STORY => $path]);
        } catch (FilesystemException $e) {
            throw new MediaProcessingException('La story n’a pas pu être préparée pour le partage.', $e->getCode(), previous: $e);
        } finally {
            $this->filesystem->remove($dir);
        }
    }

    /**
     * Copie locale d'un fichier du stockage public (null s'il n'y en a pas).
     *
     * @throws FilesystemException
     */
    private function local(?string $path, string $target): ?string
    {
        if (null === $path) {
            return null;
        }
        $this->filesystem->dumpFile($target, $this->derivativesStorage->readStream($path));

        return $target;
    }

    private function path(MediaAttachment $media, string $name, string $extension): string
    {
        return \sprintf('%s/%s-%s.%s', $media->getCreatedAt()->format('Y/m'), $media->getId()->toBase58(), $name, $extension);
    }
}
