<?php

declare(strict_types=1);

namespace App\Web\Controller\Payload;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * État du diaporama joué par un téléviseur, envoyé régulièrement à la télécommande (téléphone).
 */
final readonly class ScreenState
{
    public function __construct(
        #[Assert\Range(min: -1, max: 100_000)]
        public int $index = -1,
        #[Assert\Range(min: 0, max: 100_000)]
        public int $total = 0,
        public bool $started = false,
        public bool $playing = false,
        public bool $paused = false,
        public bool $ended = false,
        public bool $muted = false,
        #[Assert\Range(min: 0, max: 1_000_000)]
        public int $seq = 0,
    ) {
    }

    /**
     * @return array<string, scalar>
     */
    public function toArray(): array
    {
        return ['index' => $this->index, 'total' => $this->total, 'started' => $this->started, 'playing' => $this->playing, 'paused' => $this->paused, 'ended' => $this->ended, 'muted' => $this->muted, 'seq' => $this->seq];
    }
}
