<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application;

use App\Core\Domain\Account\Account;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Import\Instagram\Infrastructure\Doctrine\ImportItemRepository;

/**
 * Publications du compte qui existent déjà sous une autre forme : repost automatique entre Instagram et Facebook
 * (l'archive de l'un contient alors les publications de l'autre, déjà importées), envoi depuis Socialize.
 * Les empreintes de fichiers diffèrent d'un réseau à l'autre : on rapproche la légende et la date.
 */
final readonly class CrosspostDuplicates
{
    /** Écart toléré entre deux publications de même légende (le repost peut être différé). */
    public const int CAPTION_WINDOW = 6 * 3600;

    /** Écart toléré quand l'archive signale elle-même un partage entre Instagram et Facebook. */
    public const int CROSSPOSTED_WINDOW = 24 * 3600;

    /** Écart toléré entre deux publications sans légende, qui doivent aussi compter autant de médias. */
    public const int UNCAPTIONED_WINDOW = 10 * 60;

    /** Longueur minimale d'une légende pour la reconnaître à son début (légende complétée ou tronquée). */
    public const int PREFIX_MIN_LENGTH = 20;

    public function __construct(
        private PostRepository $posts,
        private ImportItemRepository $items,
    ) {
    }

    /**
     * Publications du compte, chargées une fois avant l'analyse d'une archive.
     */
    public function for(Account $account): CrosspostMatcher
    {
        $candidates = [];
        foreach ($this->posts->footprintsOf($account) as $post) {
            $candidates[] = ['id' => $post['id'], 'caption' => self::normalize($post['caption']), 'at' => $post['at']->getTimestamp(), 'media' => $post['media']];
        }
        foreach ($this->items->importedElsewhereFootprints($account) as $item) {
            $candidates[] = ['id' => null, 'caption' => self::normalize($item['caption']), 'at' => $item['at']->getTimestamp(), 'media' => $item['media']];
        }
        usort($candidates, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return new CrosspostMatcher($candidates);
    }

    /**
     * Légende comparable : encodage réparé, minuscules, espaces compactés, sans ponctuation ni espaces aux bords.
     */
    public static function normalize(string $caption): string
    {
        $text = mb_strtolower(InstagramText::fix($caption));
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return (string) preg_replace('/^[\s\p{P}]+|[\s\p{P}]+$/u', '', $text);
    }
}
