<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

/**
 * Habillage d'un texte de story, comme sur Instagram.
 */
enum TextBackground: string
{
    /** Texte seul, avec une ombre douce pour rester lisible. */
    case None = 'none';
    /** Fond plein de la couleur choisie, texte contrasté. */
    case Solid = 'solid';
    /** Fond sombre translucide, texte de la couleur choisie. */
    case Translucent = 'translucent';
    /** Texte blanc entouré de la couleur choisie. */
    case Outline = 'outline';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Sans fond',
            self::Solid => 'Fond plein',
            self::Translucent => 'Fond translucide',
            self::Outline => 'Contour',
        };
    }
}
