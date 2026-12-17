<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

/**
 * Calques posés sur une story (textes et stickers), du plus bas au plus haut.
 */
final readonly class StoryLayers
{
    /** Textes au plus par story. */
    public const int MAX = 10;
    /** Stickers au plus par story. */
    public const int MAX_STICKERS = 10;

    /**
     * @param list<StoryText|StorySticker> $layers
     */
    private function __construct(public array $layers)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param list<StoryText|StorySticker> $layers
     */
    public static function of(array $layers): self
    {
        $texts = \count(array_filter($layers, static fn (StoryText|StorySticker $l): bool => $l instanceof StoryText));
        if ($texts > self::MAX) {
            throw new \DomainException(\sprintf('Une story porte %d textes au plus.', self::MAX));
        }
        if (\count($layers) - $texts > self::MAX_STICKERS) {
            throw new \DomainException(\sprintf('Une story porte %d stickers au plus.', self::MAX_STICKERS));
        }

        return new self($layers);
    }

    /**
     * Calques lus depuis le JSON de l'éditeur ou de la base ($trusted : fichiers des images repris) ; les calques
     * vides ou d'un type inconnu sont ignorés.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data, bool $trusted = false): self
    {
        $layers = [];
        foreach ($data as $layer) {
            if (!\is_array($layer)) {
                continue;
            }
            $parsed = match ($layer['type'] ?? 'text') {
                'text' => StoryText::fromArray($layer),
                'sticker' => StorySticker::fromArray($layer, $trusted),
                default => null,
            };
            if (null !== $parsed) {
                $layers[] = $parsed;
            }
        }

        return self::of($layers);
    }

    /**
     * Mêmes calques, une image remplacée (copiée sur l'instance).
     */
    public function replace(int $index, StorySticker $sticker): self
    {
        return new self(array_values(array_replace($this->layers, [$index => $sticker])));
    }

    /**
     * Sans les images qui n'ont pas pu être copiées.
     */
    public function withoutMissingFiles(): self
    {
        return new self(array_values(array_filter($this->layers, static fn (StoryText|StorySticker $l): bool => !$l instanceof StorySticker || !$l->needsFile())));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(static fn (StoryText|StorySticker $l): array => $l->toArray(), $this->layers);
    }

    public function isEmpty(): bool
    {
        return [] === $this->layers;
    }

    /**
     * @return list<StoryText>
     */
    public function texts(): array
    {
        return array_values(array_filter($this->layers, static fn (StoryText|StorySticker $l): bool => $l instanceof StoryText));
    }

    /**
     * @return list<StorySticker>
     */
    public function stickers(): array
    {
        return array_values(array_filter($this->layers, static fn (StoryText|StorySticker $l): bool => $l instanceof StorySticker));
    }

    /**
     * Les textes, puis les mentions, hashtags et lieux, un par ligne (légende, notification, texte alternatif).
     */
    public function plainText(): string
    {
        $lines = array_map(static fn (StoryText $t): string => $t->content, $this->texts());
        foreach ($this->stickers() as $sticker) {
            if (\in_array($sticker->kind, [StickerKind::Mention, StickerKind::Hashtag, StickerKind::Location], true)) {
                $lines[] = StickerKind::Location === $sticker->kind ? '📍 '.$sticker->content : $sticker->content;
            }
        }

        return implode("\n", $lines);
    }
}
