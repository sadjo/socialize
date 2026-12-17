<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

/**
 * Police d'un texte de story. Les fichiers (libres, licence OFL) sont dans assets/fonts/story.
 */
enum StoryFont: string
{
    case Classic = 'classic';
    case Serif = 'serif';
    case Typewriter = 'typewriter';
    case Handwriting = 'handwriting';
    case Strong = 'strong';
    case Neon = 'neon';

    public function label(): string
    {
        return match ($this) {
            self::Classic => 'Classique',
            self::Serif => 'Élégante',
            self::Typewriter => 'Machine à écrire',
            self::Handwriting => 'Manuscrite',
            self::Strong => 'Affiche',
            self::Neon => 'Néon',
        };
    }
}
