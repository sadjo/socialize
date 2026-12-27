<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application\Format;

use App\Import\Instagram\Application\InstagramText;
use App\Import\Instagram\Domain\ArchiveSource;
use App\Import\Instagram\Domain\ItemKind;
use App\Import\Instagram\Infrastructure\ArchiveReader;

/**
 * Export JSON d'Instagram. Fichiers lus, où qu'ils soient dans l'archive :
 * - posts_1.json, posts_2.json… : publications (carrousels, vidéos) ;
 * - archived_posts.json : publications archivées ;
 * - stories.json : stories ;
 * - posts.json : métadonnées des publications (latitude et longitude), rapprochées par leur date.
 */
final readonly class InstagramFormat implements ArchiveFormat
{
    /** Écart toléré entre la date d'une publication et celle de ses métadonnées. */
    private const int METADATA_TOLERANCE = 2;

    public function source(): ArchiveSource
    {
        return ArchiveSource::Instagram;
    }

    public function supports(ArchiveReader $archive): bool
    {
        return [] !== $archive->find('/^(posts_\d+|archived_posts|stories)\.json$/');
    }

    public function entries(ArchiveReader $archive): iterable
    {
        $locations = $this->locations($archive);
        foreach ($archive->find('/^posts_\d+\.json$/') as $file) {
            foreach (MetaJson::listOf($archive->json($file), 'ig_posts') as $post) {
                $entry = $this->post(ItemKind::Post, $post, $locations);
                if ($entry instanceof ArchiveEntry) {
                    yield $entry;
                }
            }
        }
        foreach ($archive->find('/^archived_posts\.json$/') as $file) {
            foreach (MetaJson::listOf($archive->json($file), 'ig_archived_post_media') as $post) {
                $entry = $this->post(ItemKind::ArchivedPost, $post, $locations);
                if ($entry instanceof ArchiveEntry) {
                    yield $entry;
                }
            }
        }
        foreach ($archive->find('/^stories\.json$/') as $file) {
            foreach (MetaJson::listOf($archive->json($file), 'ig_stories') as $story) {
                $uri = MetaJson::string($story, 'uri');
                if (null !== $uri) {
                    yield new ArchiveEntry(ItemKind::Story, MetaJson::string($story, 'title') ?? '', MetaJson::int($story, 'creation_timestamp'), [$uri], MetaJson::exif($story, 'instagram'), $story);
                }
            }
        }
    }

    /**
     * @param array<mixed>                                  $post
     * @param list<array{0: int, 1: array<string, string>}> $locations
     */
    private function post(ItemKind $kind, array $post, array $locations): ?ArchiveEntry
    {
        $media = array_values(array_filter(\is_array($post['media'] ?? null) ? $post['media'] : [], \is_array(...)));
        if ([] === $media) {
            return null;
        }
        // Publication à un seul média : la légende et la date sont parfois sur le média.
        $caption = MetaJson::string($post, 'title') ?? MetaJson::string($media[0], 'title') ?? '';
        $timestamp = MetaJson::int($post, 'creation_timestamp') ?: MetaJson::int($media[0], 'creation_timestamp');
        $uris = [];
        foreach ($media as $m) {
            $uri = MetaJson::string($m, 'uri');
            if (null !== $uri) {
                $uris[] = $uri;
            }
        }

        $exif = MetaJson::exif($media[0], 'instagram');
        foreach ($locations as [$at, $coordinates]) {
            if (abs($at - $timestamp) <= self::METADATA_TOLERANCE) {
                $exif += $coordinates;
                break;
            }
        }

        return new ArchiveEntry($kind, $caption, $timestamp, $uris, $exif, $post, MetaJson::crossPosted($media[0]));
    }

    /**
     * Coordonnées des publications, lues dans leurs métadonnées (posts.json).
     *
     * @return list<array{0: int, 1: array<string, string>}>
     */
    private function locations(ArchiveReader $archive): array
    {
        $locations = [];
        foreach ($archive->find('/^posts\.json$/') as $file) {
            foreach (MetaJson::listOf($archive->json($file)) as $entry) {
                $values = [];
                foreach (\is_array($entry['label_values'] ?? null) ? $entry['label_values'] : [] as $label) {
                    if (\is_array($label) && \is_string($label['label'] ?? null) && \is_string($label['value'] ?? null)) {
                        $values[mb_strtolower(InstagramText::fix($label['label']))] = $label['value'];
                    }
                }
                $latitude = $values['latitude'] ?? null;
                $longitude = $values['longitude'] ?? null;
                if (is_numeric($latitude) && is_numeric($longitude) && (0.0 !== (float) $latitude || 0.0 !== (float) $longitude)) {
                    $locations[] = [MetaJson::int($entry, 'timestamp'), ['gps-latitude' => $latitude, 'gps-longitude' => $longitude]];
                }
            }
        }

        return $locations;
    }
}
