<?php

declare(strict_types=1);

namespace App\Media\Application\Slideshow;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Vidéos de diaporama pour le téléviseur : un dossier par vidéo, `slideshows/<jeton>/` dans les copies publiques,
 * servi par Caddy (`/m/slideshows/<jeton>/index.m3u8`). Le téléviseur la télécharge sans cookie : le jeton, long et
 * aléatoire, fait office d'accès. Le fichier `manifest.json` du dossier donne l'état de la fabrication et les
 * chapitres (début de chaque diapositive) ; la vidéo est supprimée après quelques heures.
 */
final readonly class SlideshowVideos
{
    public const string DIRECTORY = 'slideshows';
    public const string PLAYLIST = 'index.m3u8';
    public const string MANIFEST = 'manifest.json';
    /** Durée de conservation d'une vidéo, en secondes. */
    public const int LIFETIME = 6 * 3600;
    /** Nombre maximal de diapositives d'une vidéo (ffmpeg les ouvre toutes à la fois). */
    public const int MAX_SLIDES = 150;

    public const string PENDING = 'pending';
    public const string RENDERING = 'rendering';
    public const string READY = 'ready';
    public const string FAILED = 'failed';

    private Filesystem $files;

    public function __construct(
        #[Autowire(param: 'app.public_media_dir')]
        private string $publicDir,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
        $this->files = new Filesystem();
    }

    /**
     * Prépare le dossier et lance la fabrication. La vidéo précédente du même compte est supprimée (une seule à la
     * fois : sa fabrication s'arrête).
     *
     * @param list<array{type: 'image'|'video', path: string, duration: float, caption?: ?string, meta?: ?string}> $slides
     * @param array{path: string, start: int}|null                                                                 $music
     */
    public function start(string $owner, array $slides, bool $fill, float $crossfade, float $edgeFade, ?array $music): string
    {
        $slides = \array_slice($slides, 0, self::MAX_SLIDES);
        foreach ($this->tokens() as $token) {
            if ($owner === ($this->manifest($token)['owner'] ?? null)) {
                $this->files->remove($this->directory($token));
            }
        }

        $token = bin2hex(random_bytes(16));
        $timeline = SlideshowTimeline::of($slides, $crossfade);
        $this->files->mkdir($this->directory($token), 0o755);
        $this->write($token, [
            'owner' => $owner,
            'status' => self::PENDING,
            'progress' => 0,
            'rendered' => 0,
            'duration' => $timeline->total,
            'chapters' => $timeline->chapters,
            'expiresAt' => $this->clock->now()->getTimestamp() + self::LIFETIME,
            'error' => null,
        ]);
        $this->bus->dispatch(new RenderSlideshowVideo($token, $slides, $fill, $crossfade, $edgeFade, $music));

        return $token;
    }

    public function directory(string $token): string
    {
        return $this->publicDir.'/'.self::DIRECTORY.'/'.$token;
    }

    public function path(string $relative): string
    {
        return $this->publicDir.'/'.ltrim($relative, '/');
    }

    public function exists(string $token): bool
    {
        return 1 === preg_match('/^[0-9a-f]{32}$/', $token) && is_file($this->directory($token).'/'.self::MANIFEST);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function manifest(string $token): ?array
    {
        $file = $this->directory($token).'/'.self::MANIFEST;
        if (!is_file($file)) {
            return null;
        }
        /** @var array<string, mixed>|null $data */
        $data = json_decode((string) file_get_contents($file), true);

        return \is_array($data) ? $data : null;
    }

    /**
     * Met à jour l'état de la fabrication ; faux si la vidéo a été supprimée entre-temps (fabrication à arrêter).
     *
     * @param array<string, mixed> $changes
     */
    public function update(string $token, array $changes): bool
    {
        $manifest = $this->manifest($token);
        if (null === $manifest) {
            return false;
        }
        $this->write($token, [...$manifest, ...$changes]);

        return true;
    }

    /**
     * Supprime les vidéos expirées (et les dossiers sans état lisible).
     */
    public function purge(): int
    {
        $now = $this->clock->now()->getTimestamp();
        $removed = 0;
        foreach ($this->tokens() as $token) {
            $expiresAt = $this->manifest($token)['expiresAt'] ?? null;
            $stale = \is_int($expiresAt) ? $expiresAt < $now : filemtime($this->directory($token)) < $now - self::LIFETIME;
            if ($stale) {
                $this->files->remove($this->directory($token));
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * @return list<string>
     */
    private function tokens(): array
    {
        $root = $this->publicDir.'/'.self::DIRECTORY;
        if (!is_dir($root)) {
            return [];
        }

        return array_values(array_filter(scandir($root) ?: [], static fn (string $name): bool => 1 === preg_match('/^[0-9a-f]{32}$/', $name)));
    }

    /**
     * Écrit l'état d'un coup (fichier temporaire renommé) : Caddy ne sert jamais un fichier à moitié écrit.
     *
     * @param array<string, mixed> $manifest
     */
    private function write(string $token, array $manifest): void
    {
        $this->files->dumpFile($this->directory($token).'/'.self::MANIFEST, json_encode($manifest, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }
}
