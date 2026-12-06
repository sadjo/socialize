<?php

declare(strict_types=1);

namespace App\Media\Application\Slideshow;

/**
 * Fabrication de la vidéo d'un diaporama, diffusée en HLS pendant qu'elle se fabrique (transport « media »).
 *
 * Chemins relatifs au dossier des copies publiques (app.public_media_dir).
 */
final readonly class RenderSlideshowVideo
{
    /**
     * @param list<array{type: 'image'|'video', path: string, duration: float}> $slides
     * @param array{path: string, start: int}|null                              $music
     */
    public function __construct(
        public string $token,
        public array $slides,
        public bool $fill,
        public float $crossfade,
        public float $edgeFade,
        public ?array $music,
    ) {
    }
}
