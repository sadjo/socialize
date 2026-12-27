<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application\Format;

use App\Import\Instagram\Domain\ItemKind;

/**
 * Publication ou story lue dans une archive, avant son enregistrement comme élément de l'import.
 */
final readonly class ArchiveEntry
{
    /**
     * @param list<string>          $uris        chemins des médias dans l'archive, dans l'ordre du carrousel
     * @param array<string, string> $exif        métadonnées de l'archive (appareil, position…)
     * @param array<mixed>          $raw         JSON d'origine de l'élément
     * @param bool                  $crossPosted l'archive indique un partage entre Instagram et Facebook
     */
    public function __construct(
        public ItemKind $kind,
        public string $caption,
        public int $timestamp,
        public array $uris,
        public array $exif,
        public array $raw,
        public bool $crossPosted = false,
    ) {
    }
}
