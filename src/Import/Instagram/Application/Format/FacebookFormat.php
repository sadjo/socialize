<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application\Format;

use App\Import\Instagram\Domain\ArchiveSource;
use App\Import\Instagram\Domain\ItemKind;
use App\Import\Instagram\Infrastructure\ArchiveReader;

/**
 * Export JSON de Facebook (« Télécharger vos informations »). Fichiers lus, où qu'ils soient dans l'archive :
 * - your_posts__check_ins__photos_and_videos_1.json… (ou your_posts_1.json…) : publications du journal ; seules
 *   celles qui ont au moins une photo ou une vidéo sont gardées (les statuts texte et les liens partagés sont ignorés) ;
 * - archived_stories.json (ou your_stories.json) : stories.
 * Les albums, les photos où l'on est identifié, les messages et le reste de l'archive ne sont jamais lus.
 */
final readonly class FacebookFormat implements ArchiveFormat
{
    private const string POSTS = '/^your_posts(__check_ins__photos_and_videos)?(_\d+)?\.json$/';
    private const string STORIES = '/^(archived_stories|your_stories)\.json$/';

    public function source(): ArchiveSource
    {
        return ArchiveSource::Facebook;
    }

    public function supports(ArchiveReader $archive): bool
    {
        return [] !== $archive->find(self::POSTS) || [] !== $archive->find(self::STORIES);
    }

    public function entries(ArchiveReader $archive): iterable
    {
        foreach ($archive->find(self::POSTS) as $file) {
            foreach (MetaJson::listOf($archive->json($file)) as $post) {
                $media = $this->media($post);
                if ([] === $media) {
                    continue;
                }
                $timestamp = MetaJson::int($post, 'timestamp') ?: MetaJson::int($media[0], 'creation_timestamp');
                $caption = $this->text($post) ?? MetaJson::string($media[0], 'description') ?? '';
                yield new ArchiveEntry(
                    ItemKind::Post,
                    $caption,
                    $timestamp,
                    $this->uris($media),
                    MetaJson::exif($media[0], 'facebook'),
                    $post,
                    MetaJson::crossPosted($post) || MetaJson::crossPosted($media[0]),
                );
            }
        }
        foreach ($archive->find(self::STORIES) as $file) {
            foreach (MetaJson::listOf($archive->json($file)) as $story) {
                // Une story par média : une entrée peut en regrouper plusieurs.
                foreach ($this->media($story) as $media) {
                    $uri = MetaJson::string($media, 'uri');
                    if (null === $uri) {
                        continue;
                    }
                    $caption = MetaJson::string($media, 'description') ?? MetaJson::string($media, 'title') ?? $this->text($story) ?? '';
                    $timestamp = MetaJson::int($media, 'creation_timestamp') ?: MetaJson::int($story, 'timestamp');
                    yield new ArchiveEntry(ItemKind::Story, $caption, $timestamp, [$uri], MetaJson::exif($media, 'facebook'), $story);
                }
            }
        }
    }

    /**
     * Médias d'une publication : attachments[].data[].media.
     *
     * @param array<mixed> $post
     *
     * @return list<array<mixed>>
     */
    private function media(array $post): array
    {
        $media = [];
        foreach (\is_array($post['attachments'] ?? null) ? $post['attachments'] : [] as $attachment) {
            foreach (\is_array($attachment) && \is_array($attachment['data'] ?? null) ? $attachment['data'] : [] as $data) {
                if (\is_array($data) && \is_array($data['media'] ?? null) && null !== MetaJson::string($data['media'], 'uri')) {
                    $media[] = $data['media'];
                }
            }
        }

        return $media;
    }

    /**
     * Texte de la publication : data[].post.
     *
     * @param array<mixed> $post
     */
    private function text(array $post): ?string
    {
        foreach (\is_array($post['data'] ?? null) ? $post['data'] : [] as $data) {
            if (\is_array($data) && null !== MetaJson::string($data, 'post')) {
                return MetaJson::string($data, 'post');
            }
        }

        return null;
    }

    /**
     * @param list<array<mixed>> $media
     *
     * @return list<string>
     */
    private function uris(array $media): array
    {
        return array_values(array_filter(array_map(static fn (array $m): ?string => MetaJson::string($m, 'uri'), $media)));
    }
}
