<?php

declare(strict_types=1);

namespace App\Integration\Openverse\Application;

use App\Integration\Openverse\Infrastructure\OpenMojiClient;
use App\Integration\Openverse\Infrastructure\OpenverseClient;
use App\Media\Application\Story\StickerFile;
use App\Media\Application\Story\StickerLibrary;
use App\Media\Application\Story\StickerUnavailable;
use Jcupitt\Vips\Exception as VipsException;
use Jcupitt\Vips\Image;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Stickers d'OpenMoji et d'Openverse (illustrations PNG détourées, ou GIF animés), sous licence libre. Chaque fichier
 * est réécrit par libvips (PNG, ou GIF s'il est animé, 512 px au plus) et gardé un jour en cache : l'aperçu du
 * sélecteur et la copie faite à la publication ne le téléchargent qu'une fois. Les aperçus d'Openverse sont ses
 * vignettes, légères : le fichier complet n'est téléchargé que pour le sticker choisi.
 */
final readonly class StickerCatalog implements StickerLibrary
{
    /** Côté le plus long d'un sticker, en pixels. */
    public const int MAX_SIDE = 512;
    /** Côté le plus long d'un aperçu, en pixels. */
    public const int PREVIEW_SIDE = 160;
    private const int MAX_BYTES = 12 * 1024 * 1024;
    private const int MAX_FRAMES = 150;
    /** Licences libres acceptées : CC0, domaine public, CC BY, CC BY-SA. */
    private const array LICENSES = ['cc0', 'pdm', 'by', 'by-sa'];

    public function __construct(
        private OpenverseClient $openverse,
        private OpenMojiClient $openmoji,
        private CacheInterface $openverseCache,
        private LockFactory $locks,
    ) {
    }

    public function search(string $source, string $query): array
    {
        try {
            if ('openmoji' === $source) {
                return array_map(static fn (array $e): array => ['source' => 'openmoji', 'ref' => $e['hexcode'], 'title' => $e['annotation'], 'animated' => false], $this->openmoji->search($query));
            }
            $results = [];
            foreach ($this->openverse->images($query, 'gif' === $source) as $image) {
                // Licences libres seulement, même si Openverse en renvoie d'autres.
                if (\is_string($image['id'] ?? null) && \in_array($image['filetype'] ?? null, ['gif', 'png'], true) && \in_array(strtolower($this->text($image['license'] ?? null)), self::LICENSES, true)) {
                    $results[] = ['source' => 'openverse', 'ref' => $image['id'], 'title' => $this->text($image['title'] ?? null), 'animated' => 'gif' === $image['filetype']];
                }
            }

            return $results;
        } catch (OpenverseException $e) {
            throw new StickerUnavailable($e->getMessage(), $e->getCode(), previous: $e);
        }
    }

    public function file(string $source, string $ref): StickerFile
    {
        return $this->cached('sticker', $source, $ref, fn (): array => 'openmoji' === $source ? $this->openmojiFile($ref, self::MAX_SIDE) : $this->openverseFile($ref));
    }

    public function preview(string $source, string $ref): StickerFile
    {
        return $this->cached('sticker-preview', $source, $ref, function () use ($source, $ref): array {
            if ('openmoji' === $source) {
                return $this->openmojiFile($ref, self::PREVIEW_SIDE);
            }
            $this->openverseData($ref);

            return $this->encode($this->openverse->thumbnailBytes($ref), false, '', self::PREVIEW_SIDE);
        });
    }

    /**
     * @param callable(): array{bytes: string, animated: bool, width: int, height: int, credit: string} $make
     */
    private function cached(string $kind, string $source, string $ref, callable $make): StickerFile
    {
        if (!\in_array($source, ['openverse', 'openmoji'], true) || !preg_match('/^[0-9A-Za-z-]{1,64}$/', $ref)) {
            throw new StickerUnavailable('Sticker introuvable.');
        }
        try {
            /** @var array{bytes: string, animated: bool, width: int, height: int, credit: string} $file */
            $file = $this->openverseCache->get($kind.'.'.$source.'.'.strtolower($ref), static function (ItemInterface $item) use ($make): array {
                $item->expiresAfter(86400);

                return $make();
            });
        } catch (OpenverseException $e) {
            throw new StickerUnavailable($e->getMessage(), $e->getCode(), previous: $e);
        }

        return new StickerFile($file['bytes'], $file['animated'], $file['width'], $file['height'], $file['credit']);
    }

    /**
     * @return array{bytes: string, animated: bool, width: int, height: int, credit: string}
     */
    private function openmojiFile(string $hexcode, int $side): array
    {
        return $this->encode($this->openmoji->svg($hexcode), false, \sprintf('OpenMoji · %s · CC BY-SA 4.0', $this->openmoji->annotation($hexcode)), $side);
    }

    /**
     * @return array{bytes: string, animated: bool, width: int, height: int, credit: string}
     */
    private function openverseFile(string $id): array
    {
        $data = $this->openverseData($id);
        $url = \is_string($data['url'] ?? null) ? $data['url'] : throw new OpenverseException('Image introuvable sur Openverse.');
        $bytes = $this->openverse->fetch($url, self::MAX_BYTES);
        $credit = \sprintf('%s · %s · %s', trim($this->text($data['title'] ?? null)) ?: 'Sans titre', trim($this->text($data['creator'] ?? null)) ?: 'Auteur inconnu', $this->licenseLabel(strtolower($this->text($data['license'] ?? null)), $this->text($data['license_version'] ?? null)));

        return $this->encode($bytes, null, mb_substr($credit, 0, 300), self::MAX_SIDE);
    }

    /**
     * Fiche d'une image d'Openverse, refusée si sa licence n'est pas libre.
     *
     * @return array<mixed>
     */
    private function openverseData(string $id): array
    {
        $data = $this->openverse->image($id);
        if (!\in_array(strtolower($this->text($data['license'] ?? null)), self::LICENSES, true)) {
            throw new OpenverseException('Cette image n’est pas sous licence libre.');
        }

        return $data;
    }

    /**
     * Réécrit l'image (animée si $animated, ou selon son nombre d'images si null) : PNG ou GIF de $side px au plus.
     * Un fichier à la fois : libvips (dessin des SVG surtout) n'aime pas les appels simultanés depuis plusieurs fils du
     * serveur web, et le sélecteur demande plusieurs aperçus à la fois. Le téléchargement, lui, se fait avant.
     *
     * @return array{bytes: string, animated: bool, width: int, height: int, credit: string}
     */
    private function encode(string $bytes, ?bool $animated, string $credit, int $side): array
    {
        $lock = $this->locks->createLock('sticker-render', 60);
        $lock->acquire(true);
        try {
            if (null === $animated) {
                $first = Image::newFromBuffer($bytes, '', ['access' => 'sequential']);
                $pages = $first->typeof('n-pages') > 0 && is_numeric($first->get('n-pages')) ? (int) $first->get('n-pages') : 1;
                $animated = $pages > 1 && $pages <= self::MAX_FRAMES;
            }
            // Mise à l'échelle par thumbnail : un SVG est dessiné à la bonne taille, un GIF animé garde ses images.
            $image = Image::thumbnail_buffer($bytes, $side, ['height' => $side, 'size' => 'both', 'option_string' => $animated ? 'n=-1' : '']);
            $height = $animated && $image->typeof('page-height') > 0 && is_numeric($image->get('page-height')) ? (int) $image->get('page-height') : $image->height;
            $image = $image->colourspace('srgb');
            if (!$image->hasAlpha()) {
                $image = $image->bandjoin(255);
            }
            $out = $animated ? $image->writeToBuffer('.gif') : $image->writeToBuffer('.png', ['compression' => 6, 'strip' => true]);

            return ['bytes' => $out, 'animated' => $animated, 'width' => $image->width, 'height' => $height, 'credit' => $credit];
        } catch (VipsException $e) {
            throw new OpenverseException('Image illisible.', $e->getCode(), previous: $e);
        } finally {
            $lock->release();
        }
    }

    private function licenseLabel(string $license, string $version): string
    {
        return match ($license) {
            'cc0' => 'CC0',
            'pdm' => 'Domaine public',
            default => trim('CC '.strtoupper($license).' '.$version),
        };
    }

    private function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
