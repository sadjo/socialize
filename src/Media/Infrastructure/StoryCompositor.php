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
     * Image fixe de la story : la photo (ou l'image donnée) recadrée en 9:16, textes incrustés, en JPEG.
     *
     * @throws MediaProcessingException
     */
    public function still(string $image, ?string $overlay, string $output): void
    {
        try {
            // Remplit le cadre, recadré au centre (comme object-fit: cover), en agrandissant au besoin une petite photo.
            $frame = Image::thumbnail($image, self::WIDTH, ['height' => self::HEIGHT, 'size' => 'both', 'crop' => 'centre']);
            $frame = $frame->colourspace('srgb');
            if ($frame->hasAlpha()) {
                $frame = $frame->flatten(['background' => [0, 0, 0]]);
            }
            if (null !== $overlay) {
                $frame = $frame->composite2(Image::newFromFile($overlay), 'over')->flatten(['background' => [0, 0, 0]]);
            }
            $frame->writeToFile($output, ['Q' => 90, 'strip' => true, 'optimize_coding' => true]);
        } catch (VipsException $e) {
            throw new MediaProcessingException('La story n’a pas pu être préparée pour le partage.', $e->getCode(), previous: $e);
        }
    }

    /**
     * Photo avec musique : plan fixe (image déjà composée par still()) et extrait de la musique.
     *
     * @param array{path: string, start: int} $music
     *
     * @throws MediaProcessingException
     */
    public function stillWithMusic(string $still, array $music, float $duration, string $output): void
    {
        $this->run([
            ...self::NICE, 'ffmpeg', '-y', '-v', 'error', '-nostats',
            '-loop', '1', '-framerate', (string) self::FPS, '-i', $still,
            '-stream_loop', '-1', '-ss', (string) $music['start'], '-i', $music['path'],
            '-filter_complex', $this->musicFilter('1:a', $duration).'[a]',
            '-map', '0:v', '-map', '[a]', '-t', $this->seconds($duration),
            '-c:v', 'libx264', '-preset', 'veryfast', '-tune', 'stillimage', '-crf', '20', '-pix_fmt', 'yuv420p', '-r', (string) self::FPS,
            '-c:a', 'aac', '-b:a', '160k', '-map_metadata', '-1', '-movflags', '+faststart', $output,
        ]);
    }

    /**
     * Vidéo de la story : recadrée en 9:16, textes incrustés, musique en boucle sous le son d'origine (volume en %).
     *
     * @param array{path: string, start: int}|null $music
     *
     * @throws MediaProcessingException
     */
    public function video(string $input, ?string $overlay, ?array $music, float $duration, int $videoVolume, bool $hasAudio, string $output): void
    {
        $duration = min($duration > 0 ? $duration : self::MAX_DURATION, self::MAX_DURATION);
        $command = [...self::NICE, 'ffmpeg', '-y', '-v', 'error', '-nostats', '-i', $input];
        $video = \sprintf('[0:v]scale=%1$d:%2$d:force_original_aspect_ratio=increase,crop=%1$d:%2$d,setsar=1,fps=%3$d', self::WIDTH, self::HEIGHT, self::FPS);
        $next = 1;
        if (null !== $overlay) {
            $command = [...$command, '-i', $overlay];
            $video .= \sprintf('[base];[base][%d:v]overlay=0:0:format=auto', $next++);
        }
        $filters = [$video.',format=yuv420p[v]'];

        if (null !== $music) {
            $command = [...$command, '-stream_loop', '-1', '-ss', (string) $music['start'], '-i', $music['path']];
            $filters[] = $this->musicFilter($next.':a', $duration).'[m]';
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
     * Extrait de la musique, de la durée voulue, en stéréo 48 kHz, avec un fondu au début et à la fin.
     */
    private function musicFilter(string $input, float $duration): string
    {
        $fade = min(self::FADE, $duration / 4);

        return \sprintf('[%1$s]atrim=0:%2$s,asetpts=PTS-STARTPTS,aresample=48000,aformat=channel_layouts=stereo,afade=t=in:st=0:d=%3$s,afade=t=out:st=%4$s:d=%3$s', $input, $this->seconds($duration), $this->seconds($fade), $this->seconds(max(0, $duration - $fade)));
    }

    private function seconds(float $value): string
    {
        return rtrim(rtrim(\sprintf('%.3F', $value), '0'), '.');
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
