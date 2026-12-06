<?php

declare(strict_types=1);

namespace App\Media\Application\Slideshow;

/**
 * Fabrication de la vidéo d'un diaporama, diffusée en HLS pendant qu'elle se fabrique (transport « media »).
 *
 * Chemins relatifs au dossier des copies publiques (app.public_media_dir). Légende de chaque diapositive : texte de la
 * publication (caption) et ligne « date · lieu » (meta), absents si les légendes sont désactivées.
 */
final readonly class RenderSlideshowVideo
{
    /**
     * @param list<array{type: 'image'|'video', path: string, duration: float, caption?: ?string, meta?: ?string, thumb?: ?string}> $slides
     * @param array{path: string, start: int}|null                                                                                  $music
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
