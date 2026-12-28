<?php

declare(strict_types=1);

namespace App\Import\Instagram\Domain;

use App\Core\Domain\Post\PostSource;

/**
 * Réseau d'origine d'une archive : reconnu à l'analyse, d'après les fichiers qu'elle contient.
 */
enum ArchiveSource: string
{
    case Instagram = 'instagram';
    case Facebook = 'facebook';

    public function label(): string
    {
        return match ($this) {
            self::Instagram => 'Instagram',
            self::Facebook => 'Facebook',
        };
    }

    public function postSource(): PostSource
    {
        return match ($this) {
            self::Instagram => PostSource::InstagramImport,
            self::Facebook => PostSource::FacebookImport,
        };
    }

    /**
     * Chapitre du guide qui décrit l'import de cette archive.
     */
    public function helpChapter(): string
    {
        return 'import-'.$this->value;
    }
}
