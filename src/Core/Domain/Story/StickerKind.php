<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

/**
 * Sorte de sticker posé sur une story.
 */
enum StickerKind: string
{
    case Emoji = 'emoji';
    /** Mention d'un compte (@nom ou @nom@instance), lien vers son profil dans la visionneuse. */
    case Mention = 'mention';
    case Hashtag = 'hashtag';
    /** Heure, au moment où le sticker a été posé. */
    case Clock = 'clock';
    /** Lieu, en texte libre. */
    case Location = 'location';
    /** Image ou GIF d'une bibliothèque libre (Openverse, OpenMoji), copié sur l'instance à la publication. */
    case Image = 'image';
}
