<?php

declare(strict_types=1);

namespace App\Media\Application\Story;

/**
 * Image d'un sticker, réécrite par le serveur : PNG, ou GIF animé.
 */
final readonly class StickerFile
{
    public function __construct(
        public string $bytes,
        public bool $animated,
        public int $width,
        public int $height,
        public string $credit,
    ) {
    }

    public function extension(): string
    {
        return $this->animated ? 'gif' : 'png';
    }

    public function mimeType(): string
    {
        return $this->animated ? 'image/gif' : 'image/png';
    }
}
