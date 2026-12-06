<?php

declare(strict_types=1);

namespace App\Media\Application\Slideshow;

/**
 * Minutage de la vidéo d'un diaporama. Chaque diapositive est un extrait de `own + fondu` secondes ; l'extrait
 * suivant commence `own` secondes plus loin, en fondu enchaîné sur la fin du précédent. Une vidéo garde toute sa
 * longueur : sa dernière seconde et quelques passent dans le fondu, comme dans le lecteur.
 */
final readonly class SlideshowTimeline
{
    /** Durée minimale d'une diapositive hors fondu, en secondes. */
    private const float MIN_OWN = 1.0;

    /**
     * @param list<float> $clips    longueur de chaque extrait, fondu compris
     * @param list<float> $chapters début de chaque diapositive dans la vidéo
     */
    private function __construct(
        public array $clips,
        public array $chapters,
        public float $total,
    ) {
    }

    /**
     * @param list<array{type: 'image'|'video', path: string, duration: float, caption?: ?string, meta?: ?string, thumb?: ?string}> $slides
     */
    public static function of(array $slides, float $crossfade): self
    {
        $clips = [];
        $chapters = [];
        $at = 0.0;
        foreach ($slides as $slide) {
            $own = 'video' === $slide['type'] ? $slide['duration'] - $crossfade : $slide['duration'];
            $own = max(self::MIN_OWN, $own);
            $chapters[] = round($at, 3);
            $clips[] = $own + $crossfade;
            $at += $own;
        }

        return new self($clips, $chapters, [] === $slides ? 0.0 : round($at + $crossfade, 3));
    }
}
