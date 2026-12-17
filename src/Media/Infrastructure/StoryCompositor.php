<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\MediaProcessingException;
use Jcupitt\Vips\Exception as VipsException;
use Jcupitt\Vips\Image;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Rendu « à plat » d'une story, tel qu'on le partage sur Instagram : cadre 1080×1920 rempli par le média (recadré au
 * centre, comme dans la visionneuse), textes de l'éditeur incrustés (PNG transparent), musique mélangée au son.
 * - photo sans musique : JPEG ;
 * - photo avec musique : MP4 d'un plan fixe, le temps de l'extrait ;
 * - vidéo : MP4, coupé à 60 s (limite des stories d'Instagram), musique en boucle sous le son d'origine choisi.
 */
final readonly class StoryCompositor
{
    public const int WIDTH = 1080;
    public const int HEIGHT = 1920;
    public const int FPS = 30;
    /** Durée maximale d'une story Instagram, en secondes. */
    public const float MAX_DURATION = 60.0;
    /** Fondu de la musique au début et à la fin, en secondes. */
    private const float FADE = 0.8;
    private const int TIMEOUT = 1800;
    private const array NICE = ['nice', '-n', '10'];

    /**
     * Calque des textes envoyé par le navigateur, vérifié et réécrit : PNG transparent 1080×1920.
     *
     * @throws MediaProcessingException
     */
    public function overlay(string $bytes): string
    {
        try {
            $image = Image::newFromBuffer($bytes, '', ['access' => 'sequential']);
            if ($image->width > 4 * self::WIDTH || $image->height > 4 * self::HEIGHT) {
                throw new MediaProcessingException('Les textes de la story sont illisibles.');
            }
            $image = $image->colourspace('srgb');
            if (!$image->hasAlpha()) {
                throw new MediaProcessingException('Les textes de la story sont illisibles.');
            }
            if (self::WIDTH !== $image->width || self::HEIGHT !== $image->height) {
                $image = $image->resize(self::WIDTH / $image->width, ['vscale' => self::HEIGHT / $image->height]);
            }

            return $image->writeToBuffer('.png', ['compression' => 6, 'strip' => true]);
        } catch (VipsException $e) {
            throw new MediaProcessingException('Les textes de la story sont illisibles.', $e->getCode(), previous: $e);
        }
    }

    /**
     * Image fixe de la story : la photo (ou l'image donnée) recadrée en 9:16, filtre de couleur, textes incrustés,
     * première image des GIF animés, en JPEG.
     *
     * @param array{matrix: list<list<float>>, offset: list<float>}|null                  $filter
     * @param list<array{file: string, x: float, y: float, size: float, rotation: float}> $animated
     *
     * @throws MediaProcessingException
     */
    public function still(string $image, ?string $overlay, string $output, ?array $filter = null, array $animated = []): void
    {
        try {
            // Remplit le cadre, recadré au centre (comme object-fit: cover), en agrandissant au besoin une petite photo.
            $frame = Image::thumbnail($image, self::WIDTH, ['height' => self::HEIGHT, 'size' => 'both', 'crop' => 'centre']);
            $frame = $frame->colourspace('srgb');
            if ($frame->hasAlpha()) {
                $frame = $frame->flatten(['background' => [0, 0, 0]]);
            }
            if (null !== $filter) {
                $frame = $frame->recomb(Image::newFromArray($filter['matrix']))->linear([1, 1, 1], array_map(static fn (float $o): float => $o * 255, $filter['offset']))->cast('uchar');
            }
            if (null !== $overlay) {
                $frame = $frame->composite2(Image::newFromFile($overlay), 'over')->flatten(['background' => [0, 0, 0]]);
            }
            foreach ($animated as $sticker) {
                $gif = Image::newFromFile($sticker['file'])->colourspace('srgb');
                if (!$gif->hasAlpha()) {
                    $gif = $gif->bandjoin(255);
                }
                $gif = $gif->resize(max(1, $sticker['size'] * self::WIDTH) / $gif->width);
                if (0.0 !== $sticker['rotation']) {
                    $gif = $gif->similarity(['angle' => $sticker['rotation'], 'background' => [0, 0, 0, 0]]);
                }
                $x = (int) round($sticker['x'] * self::WIDTH - $gif->width / 2);
                $y = (int) round($sticker['y'] * self::HEIGHT - $gif->height / 2);
                $frame = $frame->composite2($gif, 'over', ['x' => $x, 'y' => $y])->flatten(['background' => [0, 0, 0]]);
            }
            $frame->cast('uchar')->writeToFile($output, ['Q' => 90, 'strip' => true, 'optimize_coding' => true]);
        } catch (VipsException $e) {
            throw new MediaProcessingException('La story n’a pas pu être préparée pour le partage.', $e->getCode(), previous: $e);
        }
    }

    /**
     * Photo avec musique : plan fixe (image déjà composée par still()), GIF animés, et extrait de la musique.
     *
     * @param array{path: string, start: int}                                             $music
     * @param list<array{file: string, x: float, y: float, size: float, rotation: float}> $animated
     *
     * @throws MediaProcessingException
     */
    public function stillWithMusic(string $still, array $music, float $duration, string $output, array $animated = []): void
    {
        $command = [
            ...self::NICE, 'ffmpeg', '-y', '-v', 'error', '-nostats',
            '-loop', '1', '-framerate', (string) self::FPS, '-i', $still,
            '-stream_loop', '-1', '-ss', (string) $music['start'], '-i', $music['path'],
        ];
        [$command, $filters, $video] = $this->stickers($command, ['[0:v]null[s0]'], 's0', 2, $animated);
        $filters[] = \sprintf('[%s]format=yuv420p[v]', $video);
        $filters[] = $this->musicFilter('1:a', $duration).'[a]';

        $this->run([
            ...$command,
            '-filter_complex', implode(';', $filters),
            '-map', '[v]', '-map', '[a]', '-t', $this->seconds($duration),
            '-c:v', 'libx264', '-preset', 'veryfast', '-tune', [] === $animated ? 'stillimage' : 'film', '-crf', '20', '-pix_fmt', 'yuv420p', '-r', (string) self::FPS,
            '-c:a', 'aac', '-b:a', '160k', '-map_metadata', '-1', '-movflags', '+faststart', $output,
        ]);
    }

    /**
     * Vidéo de la story : recadrée en 9:16, filtre de couleur, textes et GIF incrustés, musique en boucle sous le son
     * d'origine (volume en %).
     *
     * @param array{path: string, start: int}|null                                        $music
     * @param array{matrix: list<list<float>>, offset: list<float>}|null                  $filter
     * @param list<array{file: string, x: float, y: float, size: float, rotation: float}> $animated
     *
     * @throws MediaProcessingException
     */
    public function video(string $input, ?string $overlay, ?array $music, float $duration, int $videoVolume, bool $hasAudio, string $output, ?array $filter = null, array $animated = []): void
    {
        $duration = min($duration > 0 ? $duration : self::MAX_DURATION, self::MAX_DURATION);
        $command = [...self::NICE, 'ffmpeg', '-y', '-v', 'error', '-nostats', '-i', $input];
        $video = \sprintf('[0:v]scale=%1$d:%2$d:force_original_aspect_ratio=increase,crop=%1$d:%2$d,setsar=1,fps=%3$d', self::WIDTH, self::HEIGHT, self::FPS);
        if (null !== $filter) {
            $video .= ','.$this->colorFilter($filter);
        }
        $next = 1;
        if (null !== $overlay) {
            $command = [...$command, '-i', $overlay];
            $video .= \sprintf('[base];[base][%d:v]overlay=0:0:format=auto', $next++);
        }
        $filters = [$video.'[s0]'];

        $musicInput = null;
        if (null !== $music) {
            $command = [...$command, '-stream_loop', '-1', '-ss', (string) $music['start'], '-i', $music['path']];
            $musicInput = $next++;
        }
        [$command, $filters, $last] = $this->stickers($command, $filters, 's0', $next, $animated);
        $filters[] = \sprintf('[%s]format=yuv420p[v]', $last);

        if (null !== $musicInput) {
            $filters[] = $this->musicFilter($musicInput.':a', $duration).'[m]';
            if ($hasAudio && $videoVolume > 0) {
                $filters[] = \sprintf('[0:a]volume=%s,aresample=48000,aformat=channel_layouts=stereo[o]', $this->seconds($videoVolume / 100));
                $filters[] = '[m][o]amix=inputs=2:duration=first:normalize=0[a]';
            } else {
                $filters[] = '[m]anull[a]';
            }
            $audio = ['-map', '[a]'];
        } else {
            // Sans musique : le son de la vidéo (la copie publique en a toujours un, muet au besoin).
            $audio = ['-map', '0:a?'];
        }

        $this->run([
            ...$command,
            '-filter_complex', implode(';', $filters),
            '-map', '[v]', ...$audio, '-t', $this->seconds($duration),
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '21', '-maxrate', '6000k', '-bufsize', '12000k', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '160k', '-map_metadata', '-1', '-movflags', '+faststart', $output,
        ]);
    }

    /**
     * GIF animés en boucle, mis à l'échelle, tournés et centrés sur leur position, incrustés l'un après l'autre.
     *
     * @param list<string>                                                                $command
     * @param list<string>                                                                $filters
     * @param list<array{file: string, x: float, y: float, size: float, rotation: float}> $animated
     *
     * @return array{0: list<string>, 1: list<string>, 2: string}
     */
    private function stickers(array $command, array $filters, string $label, int $input, array $animated): array
    {
        foreach ($animated as $i => $sticker) {
            $command = [...$command, '-ignore_loop', '0', '-i', $sticker['file']];
            $angle = $this->seconds(deg2rad($sticker['rotation']));
            $filters[] = \sprintf('[%d:v]scale=%d:-1,format=rgba,rotate=%s:c=none:ow=rotw(%3$s):oh=roth(%3$s)[g%d]', $input++, max(2, (int) round($sticker['size'] * self::WIDTH)), $angle, $i);
            $filters[] = \sprintf('[%s][g%d]overlay=x=%s-w/2:y=%s-h/2:shortest=0:eof_action=repeat[s%d]', $label, $i, $this->seconds($sticker['x'] * self::WIDTH), $this->seconds($sticker['y'] * self::HEIGHT), $i + 1);
            $label = 's'.($i + 1);
        }

        return [$command, $filters, $label];
    }

    /**
     * Filtre de couleur pour ffmpeg : matrice (colorchannelmixer) puis décalage (lutrgb, borné à 0–255).
     *
     * @param array{matrix: list<list<float>>, offset: list<float>} $filter
     */
    private function colorFilter(array $filter): string
    {
        $m = $filter['matrix'];
        $o = array_map(fn (float $v): string => ($v >= 0 ? '+' : '').$this->seconds($v * 255), $filter['offset']);

        return \sprintf(
            'format=rgb24,colorchannelmixer=rr=%s:rg=%s:rb=%s:gr=%s:gg=%s:gb=%s:br=%s:bg=%s:bb=%s,lutrgb=r=val%s:g=val%s:b=val%s',
            ...[...array_map($this->seconds(...), [...$m[0], ...$m[1], ...$m[2]]), ...$o],
        );
    }

    /**
     * Extrait de la musique, de la durée voulue, en stéréo 48 kHz, avec un fondu au début et à la fin.
     */
    private function musicFilter(string $input, float $duration): string
    {
        $fade = min(self::FADE, $duration / 4);

        return \sprintf('[%1$s]atrim=0:%2$s,asetpts=PTS-STARTPTS,aresample=48000,aformat=channel_layouts=stereo,afade=t=in:st=0:d=%3$s,afade=t=out:st=%4$s:d=%3$s', $input, $this->seconds($duration), $this->seconds($fade), $this->seconds(max(0, $duration - $fade)));
    }

    private function seconds(float $value): string
    {
        $text = rtrim(rtrim(\sprintf('%.4F', $value), '0'), '.');

        return '-0' === $text ? '0' : $text;
    }

    /**
     * @param list<string> $command
     *
     * @throws MediaProcessingException
     */
    private function run(array $command): void
    {
        $process = new Process($command);
        $process->setTimeout(self::TIMEOUT);
        try {
            $process->mustRun();
        } catch (ProcessFailedException $e) {
            throw new MediaProcessingException('La story n’a pas pu être préparée pour le partage.', $e->getCode(), previous: $e);
        }
    }
}
