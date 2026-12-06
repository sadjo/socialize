<?php

declare(strict_types=1);

namespace App\Media\Application\Slideshow;

use App\Media\Application\MediaProcessingException;
use App\Media\Infrastructure\FfmpegSlideshowRenderer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RenderSlideshowVideoHandler
{
    /** Écart minimal entre deux mises à jour de l'état, en secondes de vidéo fabriquée. */
    private const float PROGRESS_STEP = 2.0;

    public function __construct(
        private SlideshowVideos $videos,
        private FfmpegSlideshowRenderer $renderer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RenderSlideshowVideo $job): void
    {
        $manifest = $this->videos->manifest($job->token);
        // Vidéo supprimée (remplacée, expirée) ou déjà traitée : rien à faire.
        if (null === $manifest || SlideshowVideos::PENDING !== ($manifest['status'] ?? null) || [] === $job->slides) {
            return;
        }
        $total = is_numeric($manifest['duration'] ?? null) ? (float) $manifest['duration'] : 0.0;
        $this->videos->update($job->token, ['status' => SlideshowVideos::RENDERING]);

        $reported = 0.0;
        $onProgress = function (float $seconds) use ($job, $total, &$reported): bool {
            if ($seconds - $reported < self::PROGRESS_STEP) {
                return true;
            }
            $reported = $seconds;

            return $this->videos->update($job->token, [
                'rendered' => round($seconds, 1),
                'progress' => $total > 0 ? min(99, (int) floor($seconds / $total * 100)) : 0,
            ]);
        };

        try {
            $this->renderer->render($job, $this->videos->path(...), $this->videos->directory($job->token), SlideshowVideos::PLAYLIST, $onProgress);
            $this->videos->update($job->token, ['status' => SlideshowVideos::READY, 'progress' => 100, 'rendered' => $total]);
        } catch (MediaProcessingException $e) {
            $this->logger->warning('Échec de la vidéo du diaporama', ['token' => $job->token, 'exception' => $e]);
            // Prototype : détail technique affiché sous l'erreur, pour le diagnostic.
            $this->videos->update($job->token, ['status' => SlideshowVideos::FAILED, 'error' => 'La vidéo n’a pas pu être fabriquée.', 'detail' => mb_substr($e->getMessage(), -400)]);
        }
    }
}
