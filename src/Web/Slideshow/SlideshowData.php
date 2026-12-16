<?php

declare(strict_types=1);

namespace App\Web\Slideshow;

use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Music\MusicChoice;
use App\Core\Domain\Music\MusicTrack;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\Visibility;
use App\Core\Domain\Social\AudienceGroup;
use App\Media\Application\MediaIngestor;
use App\Media\Application\MediaProcessingException;
use App\Media\Application\MediaUrls;
use League\Flysystem\FilesystemException;

/**
 * Données JSON du lecteur de diaporama : une diapositive par photo ou vidéo des publications choisies, dans l'ordre
 * demandé, avec légendes, musiques et réglages, prêtes à être lues par Stimulus (slideshow).
 */
final readonly class SlideshowData
{
    /** Fondu enchaîné entre deux diapositives, en secondes (image et son). */
    public const float CROSSFADE = 1.2;
    /** Fondu depuis le noir au début, et vers le noir à la fin, en secondes. */
    public const float EDGE_FADE = 2.0;
    /** Durée retenue pour une vidéo dont la durée est inconnue, en secondes. */
    private const float VIDEO_FALLBACK = 15.0;

    public function __construct(
        private MediaUrls $urls,
        private MediaIngestor $ingestor,
    ) {
    }

    /**
     * Diapositives des publications choisies : celles de la liste qui sont cochées, dans la période et du type demandés.
     *
     * @param list<Post> $candidates publications du compte, de la plus récente à la plus ancienne
     *
     * @return list<array<string, mixed>>
     */
    public function slides(array $candidates, SlideshowSettings $settings): array
    {
        $posts = $this->chosen($candidates, $settings);
        $posts = match ($settings->order) {
            SlideshowSettings::ORDER_NEWEST => $posts,
            SlideshowSettings::ORDER_RANDOM => $this->shuffled($posts),
            default => array_reverse($posts),
        };

        $slides = [];
        foreach ($posts as $post) {
            $media = $this->media($post, $settings);
            if (!$settings->allMedia) {
                $media = \array_slice($media, 0, 1);
            }
            $caption = $settings->captions ? $this->plain($post->getCaption()) : '';
            $music = $settings->postMusic ? $post->getMusic() : null;
            foreach ($media as $item) {
                $slide = $this->slide($item, $settings);
                if (null === $slide) {
                    continue;
                }
                $slides[] = $slide + [
                    'post' => $post->getPublicId(),
                    'caption' => '' !== $caption ? $caption : null,
                    'alt' => $settings->captions ? $item->getAltText() : null,
                    'date' => $settings->captions ? $post->getPublishedAt()->format(\DateTimeInterface::ATOM) : null,
                    'location' => $settings->captions ? $post->getLocation() : null,
                    'music' => $music instanceof MusicTrack ? $this->music(new MusicChoice($music, $post->getMusicStart())) : null,
                ];
            }
        }

        return $slides;
    }

    /**
     * Publications du diaporama, pour les voir en liste : celles qui donnent au moins une diapositive, dans l'ordre du
     * diaporama ; en ordre aléatoire, de la plus récente à la plus ancienne (la liste ne change pas à chaque visite).
     *
     * @param list<Post> $candidates publications du compte, de la plus récente à la plus ancienne
     *
     * @return list<Post>
     */
    public function posts(array $candidates, SlideshowSettings $settings): array
    {
        $posts = array_values(array_filter($this->chosen($candidates, $settings), fn (Post $post): bool => [] !== $this->media($post, $settings)));

        return \in_array($settings->order, [SlideshowSettings::ORDER_NEWEST, SlideshowSettings::ORDER_RANDOM], true) ? $posts : array_reverse($posts);
    }

    /**
     * Publications cochées, dans la période et de la portée demandées.
     *
     * @param list<Post> $candidates
     *
     * @return list<Post>
     */
    private function chosen(array $candidates, SlideshowSettings $settings): array
    {
        $chosen = array_flip($settings->posts);

        return array_values(array_filter(
            $candidates,
            static fn (Post $post): bool => isset($chosen[$post->getPublicId()]) && $settings->inPeriod($post->getPublishedAt())
                && $settings->hasVisibility($post->getVisibility(), Visibility::Groups === $post->getVisibility() ? array_map(static fn (AudienceGroup $g): string => $g->getPublicId(), $post->getAudienceGroups()) : []),
        ));
    }

    /**
     * Photos et vidéos prêtes de la publication, du type demandé.
     *
     * @return list<MediaAttachment>
     */
    private function media(Post $post, SlideshowSettings $settings): array
    {
        return array_values(array_filter(
            $post->getMedia()->toArray(),
            static fn (MediaAttachment $m): bool => $m->isReady() && match ($settings->media) {
                SlideshowSettings::MEDIA_PHOTOS => !$m->isVideo(),
                SlideshowSettings::MEDIA_VIDEOS => $m->isVideo(),
                default => true,
            },
        ));
    }

    /**
     * @param list<array<string, mixed>> $slides
     *
     * @return array<string, mixed>
     */
    public function build(array $slides, SlideshowSettings $settings, ?MusicChoice $music, string $closeUrl, string $title): array
    {
        return [
            'title' => $title,
            'slides' => $slides,
            'music' => $music instanceof MusicChoice ? $this->music($music) : null,
            'loop' => $settings->loop,
            'fill' => SlideshowSettings::FRAMING_FILL === $settings->framing,
            'crossfade' => self::CROSSFADE,
            'edgeFade' => self::EDGE_FADE,
            'closeUrl' => $closeUrl,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function slide(MediaAttachment $media, SlideshowSettings $settings): ?array
    {
        if ($media->isVideo()) {
            $this->detectAudio($media);
            $src = $this->urls->derivative($media, MediaAttachment::DERIVATIVE_VIDEO);

            return null === $src ? null : [
                'type' => 'video',
                'src' => $src,
                'poster' => $this->urls->derivative($media, MediaAttachment::DERIVATIVE_POSTER),
                'thumb' => $this->urls->derivative($media, MediaAttachment::DERIVATIVE_THUMB) ?? $this->urls->derivative($media, MediaAttachment::DERIVATIVE_POSTER),
                'width' => $media->getWidth(),
                'height' => $media->getHeight(),
                'duration' => $media->getDuration() ?: self::VIDEO_FALLBACK,
                // Son inconnu (vidéo distante ou plus ancienne) : traité comme du son, la musique s'efface.
                'sound' => false !== $media->hasAudio(),
            ];
        }
        $src = $this->urls->derivative($media, MediaAttachment::DERIVATIVE_LARGE);

        return null === $src ? null : [
            'type' => 'image',
            'src' => $src,
            'thumb' => $this->urls->derivative($media, MediaAttachment::DERIVATIVE_THUMB) ?? $src,
            'width' => $media->getWidth(),
            'height' => $media->getHeight(),
            'duration' => (float) $settings->photoDuration,
            'sound' => false,
        ];
    }

    /**
     * Vidéo publiée avant le relevé du son : il est relevé ici, une fois pour toutes (enregistré avec le diaporama),
     * pour que la musique continue pendant une vidéo muette. En cas d'échec, le son reste inconnu.
     */
    private function detectAudio(MediaAttachment $media): void
    {
        if (null !== $media->hasAudio() || $media->isRemote()) {
            return;
        }
        try {
            $this->ingestor->detectAudio($media);
        } catch (FilesystemException|MediaProcessingException) {
            // Original illisible : la vidéo garde son son, la musique s'efface pendant elle.
        }
    }

    /**
     * @return array{src: string, start: int, credit: string}
     */
    private function music(MusicChoice $choice): array
    {
        $track = $choice->track;

        return [
            'src' => $this->urls->path($track->getPath()),
            'start' => $choice->start,
            'credit' => \sprintf('%s · %s · %s', $track->getTitle(), $track->getArtist(), $track->getLicenseLabel()),
        ];
    }

    /**
     * Légende en texte brut : sans balises ni marques de mise en forme, espaces regroupés.
     */
    private function plain(string $caption): string
    {
        $text = strip_tags(html_entity_decode($caption, \ENT_QUOTES | \ENT_HTML5));
        $text = (string) preg_replace('/(\*\*|__|~~|`)/u', '', $text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);

        return trim((string) preg_replace('/\n{3,}/u', "\n\n", $text));
    }

    /**
     * @param list<Post> $posts
     *
     * @return list<Post>
     */
    private function shuffled(array $posts): array
    {
        shuffle($posts);

        return $posts;
    }
}
