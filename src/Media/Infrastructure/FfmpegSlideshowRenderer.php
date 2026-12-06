<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\MediaProcessingException;
use App\Media\Application\Slideshow\RenderSlideshowVideo;
use App\Media\Application\Slideshow\SlideshowTimeline;
use Symfony\Component\Process\Process;

/**
 * Fabrique la vidéo d'un diaporama, écrite en HLS au fil de l'eau (segments de 2 s, une image clé chacun, liste « event » qui grandit) :
 * la lecture commence avant la fin de la fabrication.
 *
 * Chaque diapositive devient un extrait 1920×1080 à 25 i/s : photo entière sur son propre fond flou (ou écran
 * rempli), avec un mouvement Ken Burns pour les photos ; les extraits s'enchaînent en fondu (xfade), la vidéo part du
 * noir et y revient, avec la musique de fond en boucle.
 *
 * Mémoire bornée quel que soit le nombre de diapositives : les images sont fabriquées par lots de quelques
 * diapositives, l'un après l'autre (un ffmpeg par lot, qui reprend la fin de la diapositive précédente pour le fondu),
 * et passent par un tube nommé, en images brutes, vers un seul encodeur qui écrit la vidéo et la musique d'un tenant.
 */
final readonly class FfmpegSlideshowRenderer
{
    public const int WIDTH = 1920;
    public const int HEIGHT = 1080;
    /** 25 i/s : la cadence des téléviseurs européens (50 Hz), et un sixième de calcul en moins qu'à 30 i/s. */
    public const int FPS = 25;
    /** Diapositives par lot (mémoire de la fabrication, indépendante du nombre total de diapositives). */
    public const int CHUNK = 4;
    /** Agrandissement de l’image avant le Ken Burns : mouvement sans à-coups, au prix de la mémoire. */
    public const float KEN_BURNS_SCALE = 2.0;
    private const int TIMEOUT = 4 * 3600;
    private const string PIPE = 'frames.yuv';
    /** Images des légendes, une par légende affichée (`caption-001.png`…), incrustées dans les lots. */
    public const string CAPTION_FILE = 'caption-%03d.png';
    /** Longueur maximale d'une légende à l'écran, en caractères. */
    private const int CAPTION_MAX = 280;
    /** Légende en bas à gauche, sur les deux tiers de la largeur. */
    private const int CAPTION_LEFT = 96;
    private const int CAPTION_BOTTOM = 72;
    private const int CAPTION_WIDTH = 1224;
    /** Apparition et effacement d'une légende, en secondes. */
    private const float CAPTION_FADE = 0.4;
    /** Priorité basse : la fabrication cède le processeur au site et aux autres tâches. */
    private const array NICE = ['nice', '-n', '10'];

    public function __construct(private SlideshowCaptionPainter $painter)
    {
    }

    /**
     * @param callable(string): string $resolve    chemin local d'un média, à partir de son chemin relatif
     * @param callable(float): bool    $onProgress appelé avec le nombre de secondes fabriquées ; faux pour arrêter
     *
     * @throws MediaProcessingException
     */
    public function render(RenderSlideshowVideo $job, callable $resolve, string $directory, string $playlist, callable $onProgress, int $chunk = self::CHUNK): void
    {
        $timeline = SlideshowTimeline::of($job->slides, $job->crossfade);
        $pipe = $directory.'/'.self::PIPE;
        @unlink($pipe);
        if (!posix_mkfifo($pipe, 0o600)) {
            throw new MediaProcessingException('La vidéo du diaporama n’a pas pu être préparée.');
        }

        $captions = [];
        foreach ($this->captions($job, $timeline) as $k => $caption) {
            $file = $directory.'/'.\sprintf(self::CAPTION_FILE, $k + 1);
            $this->painter->paint($caption['caption'], $caption['meta'], self::CAPTION_WIDTH, $file);
            $captions[] = [...$caption, 'file' => $file];
        }

        $encoder = new Process($this->encoderCommand($job, $timeline, $resolve, $pipe, $directory, $playlist));
        $encoder->setTimeout(self::TIMEOUT);
        $encoder->start();
        // Écrivain gardé ouvert (lecture-écriture : n'attend pas l'encodeur) : le tube ne se ferme pas entre deux lots.
        $keepOpen = fopen($pipe, 'r+');
        $buffer = '';
        $error = null;

        try {
            foreach ($this->chunks(\count($job->slides), $chunk) as [$first, $last]) {
                $process = new Process($this->chunkCommand($job, $timeline, $resolve, $first, $last, $pipe, $captions));
                $process->setTimeout(self::TIMEOUT);
                $process->start();
                while ($process->isRunning()) {
                    if (!$this->progress($encoder, $buffer, $onProgress)) {
                        $process->stop(1);

                        return;
                    }
                    if (!$encoder->isRunning()) {
                        $process->stop(1);
                        break 2;
                    }
                    usleep(200_000);
                }
                if (!$process->isSuccessful()) {
                    $error = $process->getErrorOutput();
                    break;
                }
            }
        } finally {
            if (\is_resource($keepOpen)) {
                fclose($keepOpen);
            }
            if (null !== $error) {
                $encoder->stop(1);
            }
            while ($encoder->isRunning()) {
                if (!$this->progress($encoder, $buffer, $onProgress)) {
                    $encoder->stop(2);
                    break;
                }
                usleep(200_000);
            }
            @unlink($pipe);
        }

        if (null !== $error || !$encoder->isSuccessful()) {
            $detail = $error ?? $encoder->getErrorOutput();
            throw new MediaProcessingException('La vidéo du diaporama n’a pas pu être fabriquée : '.trim(substr($detail, -500)));
        }
    }

    /**
     * Lots de diapositives [première, dernière].
     *
     * @return list<array{int, int}>
     */
    public function chunks(int $count, int $size = self::CHUNK): array
    {
        $chunks = [];
        for ($first = 0; $first < $count; $first += max(1, $size)) {
            $chunks[] = [$first, min($count, $first + max(1, $size)) - 1];
        }

        return $chunks;
    }

    /**
     * Encodeur : images brutes lues dans le tube, musique en boucle (ou silence), HLS.
     *
     * @param callable(string): string $resolve
     *
     * @return list<string>
     */
    public function encoderCommand(RenderSlideshowVideo $job, SlideshowTimeline $timeline, callable $resolve, string $pipe, string $directory, string $playlist): array
    {
        $total = $timeline->total;
        $edge = $this->edge($job, $total);
        $command = [
            ...self::NICE, 'ffmpeg', '-y', '-v', 'error', '-nostats', '-progress', 'pipe:1',
            '-thread_queue_size', '512', '-f', 'rawvideo', '-pix_fmt', 'yuv420p', '-video_size', self::WIDTH.'x'.self::HEIGHT, '-framerate', (string) self::FPS, '-i', $pipe,
        ];
        if (null !== $job->music) {
            $command = [...$command, '-stream_loop', '-1', '-ss', (string) $job->music['start'], '-i', $resolve($job->music['path'])];
        } else {
            $command = [...$command, '-f', 'lavfi', '-i', 'anullsrc=channel_layout=stereo:sample_rate=48000'];
        }

        return [
            ...$command,
            '-filter_complex', \sprintf('[1:a]atrim=0:%1$s,asetpts=PTS-STARTPTS,aresample=48000,aformat=channel_layouts=stereo,afade=t=in:st=0:d=%2$s,afade=t=out:st=%3$s:d=%2$s[a]', $this->seconds($total), $this->seconds($edge), $this->seconds($total - $edge)),
            '-map', '0:v', '-map', '[a]',
            '-t', $this->seconds($total),
            // superfast : 30 % de calcul en moins que veryfast, à qualité égale ou meilleure (débit plus élevé, plafonné).
            '-c:v', 'libx264', '-preset', 'superfast', '-crf', '21', '-maxrate', '8000k', '-bufsize', '16000k', '-pix_fmt', 'yuv420p',
            // Une image clé toutes les 2 s : des segments réguliers, et des sauts précis entre diapositives.
            '-g', (string) (self::FPS * 2), '-keyint_min', (string) (self::FPS * 2), '-sc_threshold', '0',
            '-c:a', 'aac', '-b:a', '160k',
            '-f', 'hls', '-hls_time', '2', '-hls_playlist_type', 'event', '-hls_segment_type', 'mpegts',
            '-hls_flags', 'independent_segments+temp_file',
            '-hls_segment_filename', $directory.'/seg%05d.ts',
            $directory.'/'.$playlist,
        ];
    }

    /**
     * Images d'un lot, de `first` à `last` : de l'entrée en fondu de la première diapositive jusqu'au début du fondu
     * vers la suivante (la fin de la dernière diapositive pour le dernier lot). La fin de la diapositive précédente
     * est reprise pour le fondu d'entrée. Les légendes visibles pendant le lot y sont incrustées.
     *
     * @param callable(string): string                                                             $resolve
     * @param list<array{start: float, end: float, caption: ?string, meta: ?string, file: string}> $captions
     *
     * @return list<string>
     */
    public function chunkCommand(RenderSlideshowVideo $job, SlideshowTimeline $timeline, callable $resolve, int $first, int $last, string $pipe, array $captions = []): array
    {
        $count = \count($job->slides);
        $c = $job->crossfade;
        $command = [...self::NICE, 'ffmpeg', '-y', '-v', 'error', '-nostats'];
        $filters = [];
        $input = 0;
        $parts = [];

        // Fin de la diapositive précédente : ses `fondu` dernières secondes.
        if ($first > 0) {
            $previous = $first - 1;
            $own = $timeline->clips[$previous] - $c;
            $slide = $job->slides[$previous];
            $command = [...$command, ...('video' === $slide['type'] ? ['-ss', $this->seconds($own)] : []), '-i', $resolve($slide['path'])];
            $filters[] = $this->clip($job, $input, $previous, $c, $own, $timeline->clips[$previous]);
            $parts[] = $input++;
        }
        for ($i = $first; $i <= $last; ++$i) {
            $command = [...$command, '-i', $resolve($job->slides[$i]['path'])];
            $filters[] = $this->clip($job, $input, $i, $timeline->clips[$i], 0.0, $timeline->clips[$i]);
            $parts[] = $input++;
        }

        // Fondus enchaînés, comptés depuis le début du lot (entrée en fondu de la première diapositive).
        $start = $timeline->chapters[$first];
        $label = \sprintf('[c%d]', $parts[0]);

        foreach (\array_slice($parts, 1) as $k => $part) {
            $slideIndex = $first + $k + ($first > 0 ? 0 : 1);
            $offset = $first > 0 && 0 === $k ? 0.0 : $timeline->chapters[$slideIndex] - $start;
            $filters[] = \sprintf('%s[c%d]xfade=transition=fade:duration=%s:offset=%s[x%d]', $label, $part, $this->seconds($c), $this->seconds($offset), $part);
            $label = \sprintf('[x%d]', $part);
        }

        // Fenêtre du lot, en images entières (les lots se suivent sans trou ni chevauchement).
        $from = (int) round($start * self::FPS);
        $to = $last + 1 < $count ? (int) round($timeline->chapters[$last + 1] * self::FPS) : (int) round($timeline->total * self::FPS);
        $frames = max(1, $to - $from);
        $edge = $this->edge($job, $timeline->total);
        $filters[] = \sprintf('%strim=end_frame=%d,setpts=PTS-STARTPTS[base]', $label, $frames);
        $label = '[base]';

        // Légendes du lot : image fixe, fondue à son apparition et à son effacement (instants comptés depuis le lot),
        // incrustée seulement pendant qu'elle est visible.
        $length = $frames / self::FPS;
        $f = self::CAPTION_FADE;
        foreach ($captions as $k => $caption) {
            $in = $caption['start'] - $start;
            $out = $caption['end'] - $start;
            if ($out <= 0 || $in >= $length) {
                continue;
            }
            $command = [...$command, '-loop', '1', '-framerate', (string) self::FPS, '-t', $this->seconds($length), '-i', $caption['file']];
            $fades = ($in > 0 ? \sprintf(',fade=t=in:st=%s:d=%s:alpha=1', $this->seconds($in), $this->seconds($f)) : '')
                .($out < $length + $f ? \sprintf(',fade=t=out:st=%s:d=%s:alpha=1', $this->seconds(max(0.0, $out - $f)), $this->seconds($f)) : '');
            $filters[] = \sprintf('[%d:v]format=rgba%s[t%d]', $input, $fades, $k);
            $filters[] = \sprintf("%s[t%d]overlay=x=%d:y=H-h-%d:eof_action=pass:enable='between(t,%s,%s)'[o%d]", $label, $k, self::CAPTION_LEFT - SlideshowCaptionPainter::PADDING, self::CAPTION_BOTTOM - SlideshowCaptionPainter::PADDING, $this->seconds(max(0.0, $in)), $this->seconds($out), $k);
            $label = \sprintf('[o%d]', $k);
            ++$input;
        }

        $chain = $label.'null';
        if (0 === $first) {
            $chain .= \sprintf(',fade=t=in:st=0:d=%s', $this->seconds($edge));
        }
        if ($last === $count - 1) {
            $chain .= \sprintf(',fade=t=out:st=%s:d=%s', $this->seconds($length - $edge), $this->seconds($edge));
        }
        // Lot plus court que prévu (vidéo plus courte qu'annoncé) : complété, pour garder le minutage des chapitres.
        // Images renumérotées et toutes écrites (fps_mode passthrough) : après les fondus, des horodatages arrondis se
        // répètent, et ffmpeg écarterait ces images (lot trop court, minutage des chapitres décalé).
        $filters[] = $chain.\sprintf(',settb=1/%1$d,setpts=N,tpad=stop_mode=clone:stop=%2$d,trim=end_frame=%2$d,format=yuv420p[v]', self::FPS, $frames);

        return [...$command, '-filter_complex', implode(';', $filters), '-map', '[v]', '-fps_mode', 'passthrough', '-f', 'rawvideo', '-pix_fmt', 'yuv420p', $pipe];
    }

    /**
     * Extrait `[c<input>]` de la diapositive `slide` : `length` secondes à partir de `from` (dans un extrait complet
     * de `full` secondes) ; cadrage, Ken Burns (photo), cadence et longueur exactes.
     */
    private function clip(RenderSlideshowVideo $job, int $input, int $slide, float $length, float $from, float $full): string
    {
        $w = self::WIDTH;
        $h = self::HEIGHT;
        $frame = $job->fill
            ? \sprintf('scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d', $w, $h, $w, $h)
            // Photo entière sur un fond flou fait de la même image (flou calculé en petit, peu coûteux).
            : \sprintf('split[b%1$d][f%1$d];[b%1$d]scale=320:180:force_original_aspect_ratio=increase,crop=320:180,boxblur=12:2,eq=brightness=-0.22:saturation=1.2,scale=%2$d:%3$d[bg%1$d];[f%1$d]scale=%2$d:%3$d:force_original_aspect_ratio=decrease[fg%1$d];[bg%1$d][fg%1$d]overlay=(W-w)/2:(H-h)/2', $input, $w, $h);

        if ('image' === $job->slides[$slide]['type']) {
            // Photo : une seule image, composée une fois ; zoompan en tire toutes les images du mouvement.
            $chain = \sprintf('[%d:v]setsar=1,%s,%s', $input, $frame, $this->kenBurns($job->token, $slide, $full, $from, $length));
        } else {
            // Vidéo plus courte qu'annoncé : sa dernière image est prolongée.
            $chain = \sprintf('[%d:v]fps=%d,setsar=1,%s,tpad=stop_mode=clone:stop_duration=%s', $input, self::FPS, $frame, $this->seconds($length));
        }

        // Cadence constante et base de temps commune : exigées par xfade (perdues en route par overlay et zoompan).
        return \sprintf('%s,trim=duration=%s,setpts=PTS-STARTPTS,fps=%d,settb=1/%d,format=yuv420p,setsar=1[c%d]', $chain, $this->seconds($length), self::FPS, self::FPS, $input);
    }

    /**
     * Léger zoom (avant ou arrière) et glissement dans une direction au hasard, comme le lecteur. Tiré au hasard une
     * fois par diapositive (le même dans les deux lots qui la montrent), calculé sur une image deux fois plus grande
     * pour un mouvement sans à-coups ; `from` : instant de départ dans le mouvement complet de `full` secondes.
     */
    private function kenBurns(string $token, int $slide, float $full, float $from, float $length): string
    {
        mt_srand(crc32($token.'#'.$slide));
        $total = max(1, (int) round($full * self::FPS));
        $skip = (int) round($from * self::FPS);
        $frames = max(1, (int) round($length * self::FPS));
        $zoomIn = mt_rand(0, 9) < 6;
        $small = 1.04 + mt_rand(0, 30) / 1000;
        $large = 1.14 + mt_rand(0, 60) / 1000;
        [$start, $end] = $zoomIn ? [$small, $large] : [$large, $small];
        $angle = mt_rand(0, 628) / 100;
        $shift = 0.015 + mt_rand(0, 10) / 1000;
        $dx = cos($angle) * $shift;
        $dy = sin($angle) * $shift;
        mt_srand();

        $t = \sprintf('((on+%d)/%d)', $skip, $total);
        $zoom = \sprintf('%.4f+(%.4f)*%s', $start, $end - $start, $t);
        $x = \sprintf('max(0,min(iw-iw/zoom,(iw-iw/zoom)/2+iw*(%.4f)*(%s-0.5)))', $dx, $t);
        $y = \sprintf('max(0,min(ih-ih/zoom,(ih-ih/zoom)/2+ih*(%.4f)*(%s-0.5)))', $dy, $t);

        return \sprintf("scale=%d:%d,zoompan=z='%s':x='%s':y='%s':d=%d:s=%dx%d:fps=%d", (int) (self::WIDTH * self::KEN_BURNS_SCALE), (int) (self::HEIGHT * self::KEN_BURNS_SCALE), $zoom, $x, $y, $frames, self::WIDTH, self::HEIGHT, self::FPS);
    }

    /**
     * Légendes à afficher (aucune si les diapositives n'en ont pas) : texte de la publication, puis date et lieu en
     * plus petit, en bas à gauche, comme dans le lecteur. Chaque légende apparaît au milieu du fondu d'entrée de sa
     * diapositive et s'efface au milieu du suivant ; plusieurs diapositives d'une même publication à la suite gardent
     * la légende affichée, sans clignoter.
     *
     * @return list<array{start: float, end: float, caption: ?string, meta: ?string}>
     */
    public function captions(RenderSlideshowVideo $job, SlideshowTimeline $timeline): array
    {
        $count = \count($job->slides);
        $c = $job->crossfade;
        $edge = $this->edge($job, $timeline->total);
        $events = [];
        foreach ($job->slides as $i => $slide) {
            $caption = $this->captionText($slide['caption'] ?? null);
            $meta = $this->captionText($slide['meta'] ?? null);
            if (null === $caption && null === $meta) {
                continue;
            }
            $start = 0 === $i ? $edge : $timeline->chapters[$i] + $c / 2;
            $end = $i + 1 < $count ? $timeline->chapters[$i + 1] + $c / 2 : $timeline->total - $edge;
            if ($end <= $start) {
                continue; // Diapositive finale plus courte que le fondu au noir : pas le temps d'afficher sa légende.
            }
            $last = array_key_last($events);
            if (null !== $last && [$events[$last]['caption'], $events[$last]['meta']] === [$caption, $meta] && abs($events[$last]['end'] - $start) < 0.01) {
                $events[$last]['end'] = $end;
            } else {
                $events[] = ['start' => $start, 'end' => $end, 'caption' => $caption, 'meta' => $meta];
            }
        }

        return $events;
    }

    /** Texte d'une légende : sans espaces autour, raccourci au besoin ; null s'il est vide. */
    private function captionText(?string $text): ?string
    {
        $text = null === $text ? '' : trim((string) preg_replace('/\R{2,}/u', "\n", $text));
        if ('' === $text) {
            return null;
        }

        return mb_strlen($text) > self::CAPTION_MAX ? rtrim(mb_substr($text, 0, self::CAPTION_MAX - 1)).'…' : $text;
    }

    /**
     * Lit l'avancement de l'encodeur ; faux s'il faut arrêter (vidéo supprimée).
     *
     * @param callable(float): bool $onProgress
     */
    private function progress(Process $encoder, string &$buffer, callable $onProgress): bool
    {
        $buffer .= $encoder->getIncrementalOutput();
        $keep = true;
        while (false !== ($eol = strpos($buffer, "\n"))) {
            $line = substr($buffer, 0, $eol);
            $buffer = substr($buffer, $eol + 1);
            if (str_starts_with($line, 'out_time_us=') && is_numeric($value = substr($line, 12))) {
                $keep = $onProgress((float) $value / 1_000_000) && $keep;
            }
        }

        return $keep;
    }

    private function edge(RenderSlideshowVideo $job, float $total): float
    {
        return min($job->edgeFade, $total / 3);
    }

    private function seconds(float $value): string
    {
        return number_format($value, 3, '.', '');
    }
}
