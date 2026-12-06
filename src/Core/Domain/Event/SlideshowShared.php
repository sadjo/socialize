<?php

declare(strict_types=1);

namespace App\Core\Domain\Event;

use App\Core\Domain\Slideshow\SlideshowShare;

/**
 * Un diaporama vient d'être partagé avec un compte, d'ici ou du fédivers.
 */
final readonly class SlideshowShared
{
    public function __construct(
        public SlideshowShare $share,
    ) {
    }
}
