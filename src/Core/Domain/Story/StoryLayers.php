<?php

declare(strict_types=1);

namespace App\Core\Domain\Story;

/**
 * Calques posés sur une story (textes), du plus bas au plus haut.
 */
final readonly class StoryLayers
{
    public const int MAX = 10;

    /**
     * @param list<StoryText> $texts
     */
    private function __construct(public array $texts)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param list<StoryText> $texts
     */
    public static function of(array $texts): self
    {
        if (\count($texts) > self::MAX) {
            throw new \DomainException(\sprintf('Une story porte %d textes au plus.', self::MAX));
        }

        return new self($texts);
    }

    /**
     * Calques lus depuis le JSON de l'éditeur (ou de la base) : les calques vides ou d'un type inconnu sont ignorés.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $texts = [];
        foreach ($data as $layer) {
            if (!\is_array($layer) || 'text' !== ($layer['type'] ?? 'text')) {
                continue;
            }
            $text = StoryText::fromArray($layer);
            if ($text instanceof StoryText) {
                $texts[] = $text;
            }
        }

        return self::of($texts);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(static fn (StoryText $t): array => $t->toArray(), $this->texts);
    }

    public function isEmpty(): bool
    {
        return [] === $this->texts;
    }

    /**
     * Les textes, un par ligne (légende, notification, texte alternatif).
     */
    public function plainText(): string
    {
        return implode("\n", array_map(static fn (StoryText $t): string => $t->content, $this->texts));
    }
}
