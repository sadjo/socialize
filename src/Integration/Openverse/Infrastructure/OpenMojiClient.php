<?php

declare(strict_types=1);

namespace App\Integration\Openverse\Infrastructure;

use App\Integration\Openverse\Application\OpenverseException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * OpenMoji (https://openmoji.org, CC BY-SA 4.0) : emojis libres dessinés, servis par le CDN jsDelivr depuis le
 * paquet npm. Bibliothèque de stickers complémentaire d'Openverse, consultée par le serveur seulement.
 */
final readonly class OpenMojiClient
{
    public const string VERSION = '15.1.0';
    public const string BASE = 'https://cdn.jsdelivr.net/npm/openmoji@'.self::VERSION.'/';
    private const int MAX_RESULTS = 60;

    public function __construct(
        private OpenverseClient $http,
        private CacheInterface $openverseCache,
    ) {
    }

    /**
     * Emojis dont le nom ou les mots-clés (en anglais) contiennent la recherche ; sans recherche, les visages.
     *
     * @return list<array{hexcode: string, annotation: string}>
     */
    public function search(string $query): array
    {
        $query = mb_strtolower(trim($query));
        $results = [];
        foreach ($this->catalog() as $emoji) {
            $haystack = $emoji['annotation'].' '.$emoji['tags'];
            if ('' === $query ? 'smileys-emotion' === $emoji['group'] : str_contains($haystack, $query)) {
                $results[] = ['hexcode' => $emoji['hexcode'], 'annotation' => $emoji['annotation']];
                if (\count($results) >= self::MAX_RESULTS) {
                    break;
                }
            }
        }

        return $results;
    }

    /**
     * Nom d'un emoji (anglais), ou null s'il n'existe pas.
     */
    public function annotation(string $hexcode): ?string
    {
        foreach ($this->catalog() as $emoji) {
            if ($emoji['hexcode'] === $hexcode) {
                return $emoji['annotation'];
            }
        }

        return null;
    }

    /**
     * Dessin SVG d'un emoji.
     */
    public function svg(string $hexcode): string
    {
        if (!preg_match('/^[0-9A-F]{2,8}(?:-[0-9A-F]{2,8}){0,9}$/', $hexcode) || null === $this->annotation($hexcode)) {
            throw new OpenverseException('Emoji introuvable.');
        }

        return $this->http->fetch(self::BASE.'color/svg/'.$hexcode.'.svg', 512 * 1024);
    }

    /**
     * Catalogue (sans les variantes de couleur de peau), gardé une semaine.
     *
     * @return list<array{hexcode: string, annotation: string, tags: string, group: string}>
     */
    private function catalog(): array
    {
        /** @var list<array{hexcode: string, annotation: string, tags: string, group: string}> $catalog */
        $catalog = $this->openverseCache->get('openmoji.catalog.'.self::VERSION, function (ItemInterface $item): array {
            $item->expiresAfter(7 * 86400);
            try {
                $data = json_decode($this->http->fetch(self::BASE.'data/openmoji.json', 16 * 1024 * 1024), true, 8, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new OpenverseException('Catalogue d’OpenMoji illisible.', $e->getCode(), previous: $e);
            }
            $catalog = [];
            foreach (\is_array($data) ? $data : [] as $emoji) {
                if (!\is_array($emoji) || '' !== ($emoji['skintone'] ?? '') || !\is_string($emoji['hexcode'] ?? null) || 'extras-unicode' === ($emoji['group'] ?? '')) {
                    continue;
                }
                $text = static fn (string $key): string => \is_scalar($emoji[$key] ?? null) ? (string) $emoji[$key] : '';
                $catalog[] = [
                    'hexcode' => $emoji['hexcode'],
                    'annotation' => mb_strtolower($text('annotation')),
                    'tags' => mb_strtolower(trim($text('tags').', '.$text('openmoji_tags'), ', ')),
                    'group' => $text('group'),
                ];
            }

            return $catalog;
        });

        return $catalog;
    }
}
