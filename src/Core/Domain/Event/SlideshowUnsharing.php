<?php

declare(strict_types=1);

namespace App\Core\Domain\Event;

use App\Core\Domain\Slideshow\SlideshowShare;

/**
 * Un partage de diaporama va être retiré (ou son diaporama supprimé) : le partage existe encore.
 */
final readonly class SlideshowUnsharing
{
    public function __construct(
        public SlideshowShare $share,
    ) {
    }
}
