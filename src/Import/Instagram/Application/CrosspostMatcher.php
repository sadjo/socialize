<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application;

use Symfony\Component\Uid\Uuid;

/**
 * Rapprochement des éléments d'une archive avec les publications existantes du compte (voir CrosspostDuplicates).
 * Chaque publication existante ne sert qu'une fois.
 */
final class CrosspostMatcher
{
    /** @var array<int, true> candidats déjà rapprochés d'un élément de l'archive */
    private array $used = [];

    /**
     * @param list<array{id: ?Uuid, caption: string, at: int, media: int}> $candidates triés par date, légendes normalisées
     */
    public function __construct(private readonly array $candidates)
    {
    }

    /**
     * Publication existante qui semble être celle-ci, la plus proche dans le temps.
     *
     * @return array{id: ?Uuid, at: \DateTimeImmutable}|null
     */
    public function find(string $caption, int $timestamp, int $mediaCount, bool $crossPosted): ?array
    {
        $caption = CrosspostDuplicates::normalize($caption);
        $window = '' === $caption ? CrosspostDuplicates::UNCAPTIONED_WINDOW : ($crossPosted ? CrosspostDuplicates::CROSSPOSTED_WINDOW : CrosspostDuplicates::CAPTION_WINDOW);
        $best = null;
        for ($i = $this->firstFrom($timestamp - $window), $n = \count($this->candidates); $i < $n && $this->candidates[$i]['at'] <= $timestamp + $window; ++$i) {
            $candidate = $this->candidates[$i];
            if (isset($this->used[$i]) || !$this->sameContent($caption, $mediaCount, $candidate['caption'], $candidate['media'])) {
                continue;
            }
            if (null === $best || abs($candidate['at'] - $timestamp) < abs($this->candidates[$best]['at'] - $timestamp)) {
                $best = $i;
            }
        }
        if (null === $best) {
            return null;
        }
        $this->used[$best] = true;

        return ['id' => $this->candidates[$best]['id'], 'at' => new \DateTimeImmutable('@'.$this->candidates[$best]['at'])];
    }

    private function sameContent(string $caption, int $mediaCount, string $other, int $otherMedia): bool
    {
        if ('' === $caption || '' === $other) {
            return '' === $caption && '' === $other && $mediaCount === $otherMedia;
        }
        if ($caption === $other) {
            return true;
        }
        $shorter = mb_strlen($caption) <= mb_strlen($other) ? $caption : $other;
        $longer = $shorter === $caption ? $other : $caption;

        return mb_strlen($shorter) >= CrosspostDuplicates::PREFIX_MIN_LENGTH && str_starts_with($longer, $shorter);
    }

    /**
     * Premier candidat à partir de cette date (recherche dichotomique).
     */
    private function firstFrom(int $timestamp): int
    {
        [$low, $high] = [0, \count($this->candidates)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->candidates[$middle]['at'] < $timestamp) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
