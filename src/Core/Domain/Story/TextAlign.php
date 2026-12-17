<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

enum TextAlign: string
{
    case Left = 'left';
    case Center = 'center';
    case Right = 'right';
}
