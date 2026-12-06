<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\MediaProcessingException;
use App\Media\Application\Slideshow\RenderSlideshowVideo;
use App\Media\Application\Slideshow\SlideshowTimeline;
use Symfony\Component\Process\Process;

/**
 * Fabrique la vidéo d'un diaporama en un seul passage ffmpeg, écrite en HLS au fil de l'eau (segments de 4 s,
 * liste « event » qui grandit) : la lecture commence avant la fin de la fabrication.
 *
 * Chaque diapositive devient un extrait 1920×1080 à 30 i/s : photo entière sur son propre fond flou (ou écran
 * rempli), avec un mouvement Ken Burns pour les photos ; les extraits s'enchaînent en fondu (xfade), la vidéo part du
 * noir et y revient, avec la musique de fond en boucle.
 */
final class FfmpegSlideshowRenderer
{
    public const int WIDTH = 1920;
    public const int HEIGHT = 1080;
    public const int FPS = 30;
    private const int TIMEOUT = 4 * 3600;

    /**
     * @param callable(float): bool $onProgress appelé avec le nombre de secondes fabriquées ; faux pour arrêter
     *
     * @throws MediaProcessingException
     */
    public function render(RenderSlideshowVideo $job, callable $resolve, string $directory, string $playlist, callable $onProgress): void
    {
        $process = new Process($this->command($job, $resolve, $directory, $playlist));
        $process->setTimeout(self::TIMEOUT);
        $process->start();

        $buffer = '';
        $stopped = false;
        foreach ($process as $type => $data) {
            if (Process::OUT !== $type) {
                continue;
            }
            $buffer .= $data;
            while (false !== ($eol = strpos($buffer, "\n"))) {
                $line = substr($buffer, 0, $eol);
                $buffer = substr($buffer, $eol + 1);
                if (str_starts_with($line, 'out_time_us=') && is_numeric($value = substr($line, 12)) && !$onProgress((float) $value / 1_000_000)) {
                    $process->stop(2);
                    $stopped = true;
                    break 2;
                }
            }
        }
        if (!$stopped && !$process->isSuccessful()) {
            throw new MediaProcessingException('La vidéo du diaporama n’a pas pu être fabriquée : '.trim(substr($process->getErrorOutput(), -500)));
        }
    }

    /**
     * @param callable(string): string $resolve chemin local d'un média, à partir de son chemin relatif
     *
     * @return list<string>
     */
    public function command(RenderSlideshowVideo $job, callable $resolve, string $directory, string $playlist): array
    {
        $timeline = SlideshowTimeline::of($job->slides, $job->crossfade);
        $command = ['ffmpeg', '-y', '-v', 'error', '-nostats', '-progress', 'pipe:1'];
        $filters = [];
        foreach ($job->slides as $i => $slide) {
            $length = $this->seconds($timeline->clips[$i]);
            $command = [...$command, '-i', $resolve($slide['path'])];
            $filters[] = $this->clip($i, 'image' === $slide['type'], $job->fill, $timeline->clips[$i]);
        }

        $count = \count($job->slides);
        $audio = $count;
        if (null !== $job->music) {
            $command = [...$command, '-stream_loop', '-1', '-ss', (string) $job->music['start'], '-i', $resolve($job->music['path'])];
        } else {
            $command = [...$command, '-f', 'lavfi', '-i', 'anullsrc=channel_layout=stereo:sample_rate=48000'];
        }

        // Fondus enchaînés : l'extrait i commence au début de son chapitre, sur la fin du précédent.
        $last = '[c0]';
        for ($i = 1; $i < $count; ++$i) {
            $filters[] = \sprintf('%s[c%d]xfade=transition=fade:duration=%s:offset=%s[x%d]', $last, $i, $this->seconds($job->crossfade), $this->seconds($timeline->chapters[$i]), $i);
            $last = \sprintf('[x%d]', $i);
        }
        $total = $timeline->total;
        $edge = $this->seconds(min($job->edgeFade, $total / 3));
        $filters[] = \sprintf('%sfade=t=in:st=0:d=%s,fade=t=out:st=%s:d=%s,format=yuv420p[v]', $last, $edge, $this->seconds($total - (float) $edge), $edge);
        $filters[] = \sprintf('[%d:a]atrim=0:%s,asetpts=PTS-STARTPTS,aresample=48000,aformat=channel_layouts=stereo,afade=t=in:st=0:d=%s,afade=t=out:st=%s:d=%s[a]', $audio, $this->seconds($total), $edge, $this->seconds($total - (float) $edge), $edge);

        return [
            ...$command,
            '-filter_complex', implode(';', $filters),
            '-map', '[v]', '-map', '[a]',
            '-t', $this->seconds($total),
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '21', '-maxrate', '8000k', '-bufsize', '16000k',
            // Une image clé toutes les 2 s : des segments réguliers, et des sauts précis entre diapositives.
            '-g', (string) (self::FPS * 2), '-keyint_min', (string) (self::FPS * 2), '-sc_threshold', '0',
            '-c:a', 'aac', '-b:a', '160k',
            '-f', 'hls', '-hls_time', '4', '-hls_playlist_type', 'event', '-hls_segment_type', 'mpegts',
            '-hls_flags', 'independent_segments+temp_file',
            '-hls_segment_filename', $directory.'/seg%05d.ts',
            $directory.'/'.$playlist,
        ];
    }

    /**
     * Extrait d'une diapositive, `[c<i>]` : cadrage, Ken Burns (photo), cadence et longueur exactes.
     */
    private function clip(int $i, bool $photo, bool $fill, float $length): string
    {
        $w = self::WIDTH;
        $h = self::HEIGHT;
        $frame = $fill
            ? \sprintf('scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d', $w, $h, $w, $h)
            // Photo entière sur un fond flou fait de la même image (flou calculé en petit, peu coûteux).
            : \sprintf('split[b%1$d][f%1$d];[b%1$d]scale=320:180:force_original_aspect_ratio=increase,crop=320:180,boxblur=12:2,eq=brightness=-0.22:saturation=1.2,scale=%2$d:%3$d[bg%1$d];[f%1$d]scale=%2$d:%3$d:force_original_aspect_ratio=decrease[fg%1$d];[bg%1$d][fg%1$d]overlay=(W-w)/2:(H-h)/2', $i, $w, $h);

        if ($photo) {
            // Photo : une seule image, composée une fois ; zoompan en tire toutes les images du mouvement.
            $chain = \sprintf('[%d:v]setsar=1,%s,%s', $i, $frame, $this->kenBurns($length));
        } else {
            // Vidéo plus courte qu'annoncé : sa dernière image est prolongée.
            $chain = \sprintf('[%d:v]fps=%d,setsar=1,%s,tpad=stop_mode=clone:stop_duration=%s', $i, self::FPS, $frame, $this->seconds($length));
        }

        // Cadence constante et base de temps commune : exigées par xfade (perdues en route par overlay et zoompan).
        return \sprintf('%s,trim=duration=%s,setpts=PTS-STARTPTS,fps=%d,settb=1/%d,format=yuv420p,setsar=1[c%d]', $chain, $this->seconds($length), self::FPS, self::FPS, $i);
    }

    /**
     * Léger zoom (avant ou arrière) et glissement dans une direction au hasard, comme le lecteur. Calculé sur une
     * image deux fois plus grande, pour un mouvement sans à-coups.
     */
    private function kenBurns(float $length): string
    {
        $frames = max(1, (int) round($length * self::FPS));
        $zoomIn = mt_rand(0, 9) < 6;
        $small = 1.04 + mt_rand(0, 30) / 1000;
        $large = 1.14 + mt_rand(0, 60) / 1000;
        [$from, $to] = $zoomIn ? [$small, $large] : [$large, $small];
        $angle = mt_rand(0, 628) / 100;
        $shift = 0.015 + mt_rand(0, 10) / 1000;
        $dx = cos($angle) * $shift;
        $dy = sin($angle) * $shift;

        $zoom = \sprintf('%.4f+(%.4f)*on/%d', $from, $to - $from, $frames);
        $x = \sprintf('max(0,min(iw-iw/zoom,(iw-iw/zoom)/2+iw*(%.4f)*(on/%d-0.5)))', $dx, $frames);
        $y = \sprintf('max(0,min(ih-ih/zoom,(ih-ih/zoom)/2+ih*(%.4f)*(on/%d-0.5)))', $dy, $frames);

        return \sprintf("scale=%d:%d,zoompan=z='%s':x='%s':y='%s':d=%d:s=%dx%d:fps=%d", self::WIDTH * 2, self::HEIGHT * 2, $zoom, $x, $y, $frames, self::WIDTH, self::HEIGHT, self::FPS);
    }

    private function seconds(float $value): string
    {
        return number_format($value, 3, '.', '');
    }
}
