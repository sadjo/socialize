<?php

declare(strict_types=1);

namespace App\Import\Instagram\Application\Format;

use App\Import\Instagram\Application\InstagramText;

/**
 * Lecture des fichiers JSON des exports de Meta (Instagram, Facebook), dont la structure varie d'une version à l'autre.
 */
final class MetaJson
{
    /** Métadonnées jamais gardées : elles identifient l'appareil ou la connexion, pas la photo. */
    private const array PRIVATE_EXIF = ['device_id', 'source_type', 'camera_position', 'upload_ip'];

    /**
     * Liste d'éléments d'un fichier JSON : directement une liste, ou sous une clé (la première liste trouvée si
     * la clé est vide).
     *
     * @return list<array<mixed>>
     */
    public static function listOf(mixed $json, string $key = ''): array
    {
        if (\is_array($json) && !array_is_list($json)) {
            if ('' !== $key) {
                $json = $json[$key] ?? null;
            } else {
                $json = array_find($json, static fn (mixed $v): bool => \is_array($v) && array_is_list($v));
            }
        }

        return \is_array($json) && array_is_list($json) ? array_values(array_filter($json, \is_array(...))) : [];
    }

    /**
     * @param array<mixed> $data
     */
    public static function string(array $data, string $key): ?string
    {
        return \is_string($data[$key] ?? null) && '' !== $data[$key] ? $data[$key] : null;
    }

    /**
     * @param array<mixed> $data
     */
    public static function int(array $data, string $key): int
    {
        return \is_int($data[$key] ?? null) ? $data[$key] : 0;
    }

    /**
     * EXIF fourni par l'archive (Meta le retire des fichiers) : appareil, objectif, position….
     *
     * @param array<mixed> $media
     *
     * @return array<string, string>
     */
    public static function exif(array $media, string $prefix): array
    {
        $exif = [];
        $metadata = \is_array($media['media_metadata'] ?? null) ? $media['media_metadata'] : [];
        foreach (['photo_metadata', 'video_metadata'] as $kind) {
            $entries = \is_array($metadata[$kind] ?? null) ? ($metadata[$kind]['exif_data'] ?? []) : [];
            foreach (\is_array($entries) ? $entries : [] as $entry) {
                foreach (\is_array($entry) ? $entry : [] as $key => $value) {
                    if (!\is_string($key) || !(\is_string($value) || \is_int($value) || \is_float($value)) || \in_array($key, self::PRIVATE_EXIF, true)) {
                        continue;
                    }
                    $name = match ($key) {
                        'latitude' => 'gps-latitude',
                        'longitude' => 'gps-longitude',
                        default => $prefix.'-'.$key,
                    };
                    $exif[$name] ??= InstagramText::fix((string) $value);
                }
            }
        }

        return $exif;
    }

    /**
     * Partage entre Instagram et Facebook signalé par l'archive (« cross_post_source »).
     *
     * @param array<mixed> $media
     */
    public static function crossPosted(array $media): bool
    {
        return \is_array($media['cross_post_source'] ?? null) && null !== self::string($media['cross_post_source'], 'source_app');
    }
}
