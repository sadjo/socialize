<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Story\Story;
use App\Core\Infrastructure\Doctrine\StoryRepository;
use App\Media\Application\ProcessVideo;
use App\Media\Application\ProcessVideoHandler;
use App\Media\Infrastructure\StoryCompositor;
use App\Tests\AppWebTestCase;
use Jcupitt\Vips\Image;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Process\Process;

/**
 * Rendu « à plat » des stories pour le partage : textes rastérisés par l'éditeur et musique incrustés.
 */
final class StoryRenderTest extends AppWebTestCase
{
    public function testTextsAreBurntIntoTheSharedPhoto(): void
    {
        $this->login($this->register('camille'));
        $this->publishForm([$this->jpeg(1080, 1920), $this->jpeg(1080, 1920)], [[['type' => 'text', 'content' => 'Chamonix']], []], [0 => $this->overlay(), 1 => $this->overlay()]);
        self::assertResponseRedirects('/');

        [$first, $second] = $this->stories();
        $media = $first->getMedia();
        self::assertNotNull($media);
        $rendered = $media->getDerivative(MediaAttachment::DERIVATIVE_STORY);
        self::assertNotNull($rendered);
        self::assertStringEndsWith('-story.jpg', $rendered, 'Photo sans musique : JPEG.');
        self::assertNotNull($media->getDerivative(MediaAttachment::DERIVATIVE_OVERLAY));

        $image = Image::newFromBuffer($this->derivatives()->read($rendered));
        self::assertSame([StoryCompositor::WIDTH, StoryCompositor::HEIGHT], [$image->width, $image->height]);
        [$red, $green] = $image->getpoint(540, 960);
        self::assertGreaterThan(200, $red, 'Le texte (carré rouge du calque) est incrusté au centre.');
        self::assertLessThan(60, $green);
        [, $green] = $image->getpoint(100, 100);
        self::assertGreaterThan(60, $green, 'Hors des textes : la photo.');

        // Story sans texte : calque ignoré, pas de rendu (le média est partagé tel quel).
        self::assertNull($second->getMedia()?->getDerivative(MediaAttachment::DERIVATIVE_OVERLAY));
        self::assertNull($second->getMedia()?->getDerivative(MediaAttachment::DERIVATIVE_STORY));

        // « Partager vers Instagram » : le rendu, en JPEG.
        $this->client->request('GET', '/stories/'.$first->getPublicId().'/partage');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertSame($this->derivatives()->read($rendered), $this->client->getInternalResponse()->getContent());

        // Les copies du rendu partent avec la story.
        $crawler = $this->client->request('GET', '/stories/mes-stories');
        $this->client->submit($crawler->filter('#story-'.$first->getPublicId().' form[action$="/supprimer"]')->form());
        self::assertFalse($this->derivatives()->fileExists($rendered));
    }

    public function testAVideoStoryIsRenderedOnceConverted(): void
    {
        $this->login($this->register('camille'));
        $this->publishForm([$this->mp4()], [[['type' => 'text', 'content' => 'Descente']]], [0 => $this->overlay()]);
        self::assertResponseRedirects('/');

        [$story] = $this->stories();
        $media = $story->getMedia();
        self::assertNotNull($media);
        self::assertNull($media->getDerivative(MediaAttachment::DERIVATIVE_STORY), 'Rendu après la conversion de la vidéo.');
        self::getContainer()->get(ProcessVideoHandler::class)(new ProcessVideo($media->getId()->toRfc4122()));

        [$story] = $this->stories();
        $media = $story->getMedia();
        self::assertNotNull($media);
        self::assertNotNull($media->getDerivative(MediaAttachment::DERIVATIVE_OVERLAY), 'Les textes survivent à la conversion.');
        $rendered = $media->getDerivative(MediaAttachment::DERIVATIVE_STORY);
        self::assertNotNull($rendered);
        self::assertStringEndsWith('-story.mp4', $rendered);
        self::assertTrue($media->sharesAsVideo());
    }

    public function testAnUnreadableTextLayerIsRefused(): void
    {
        $this->login($this->register('camille'));
        $opaque = sys_get_temp_dir().'/'.uniqid('overlay-', true).'.png';
        Image::black(1080, 1920, ['bands' => 3])->writeToFile($opaque);
        $this->publishForm([$this->jpeg(1080, 1920)], [[['type' => 'text', 'content' => 'Lac']]], [0 => new UploadedFile($opaque, 'overlay-0.png', 'image/png', null, true)]);

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.compose', 'Les textes de la story sont illisibles');
        self::assertSame([], self::getContainer()->get(StoryRepository::class)->findAll());
    }

    public function testAVideoGetsItsTextsAndMusicMixedUnderItsOwnSound(): void
    {
        $directory = sys_get_temp_dir().'/'.uniqid('story-video-', true);
        mkdir($directory);
        $music = $directory.'/music.m4a';
        $this->execute(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=5', '-c:a', 'aac', $music]);
        $overlay = $directory.'/overlay.png';
        rename($this->overlay()->getPathname(), $overlay);

        $compositor = new StoryCompositor();
        $output = $directory.'/story.mp4';
        $compositor->video($this->mp4()->getPathname(), $overlay, ['path' => $music, 'start' => 1], 2.0, 30, true, $output);
        $info = $this->probe($output);
        self::assertSame(['h264', 1080, 1920], [$info['video']['codec_name'], $info['video']['width'], $info['video']['height']]);
        self::assertSame('aac', $info['audio']['codec_name'] ?? null);
        self::assertEqualsWithDelta(2.0, $info['duration'], 0.25);

        // Photo et musique : plan fixe de la durée voulue.
        $still = $directory.'/still.jpg';
        $compositor->still($this->jpeg(800, 600)->getPathname(), $overlay, $still);
        $compositor->stillWithMusic($still, ['path' => $music, 'start' => 0], 3.0, $output);
        $info = $this->probe($output);
        self::assertSame([1080, 1920], [$info['video']['width'], $info['video']['height']]);
        self::assertSame('aac', $info['audio']['codec_name'] ?? null);
        self::assertEqualsWithDelta(3.0, $info['duration'], 0.25);

        array_map(unlink(...), glob($directory.'/*') ?: []);
        rmdir($directory);
    }

    /**
     * @param list<UploadedFile>               $media
     * @param list<list<array<string, mixed>>> $layers
     * @param array<int, UploadedFile>         $overlays
     */
    private function publishForm(array $media, array $layers, array $overlays): void
    {
        $crawler = $this->client->request('GET', '/stories/nouvelle');
        /** @var array{compose_story: array<string, mixed>} $values */
        $values = $crawler->selectButton('Partager la story')->form()->getPhpValues();
        $values['compose_story']['audience'] = 'public';
        $values['compose_story']['layers'] = json_encode($layers, \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/stories/nouvelle', $values, ['compose_story' => ['media' => $media, 'overlays' => array_values($overlays)]]);
    }

    /** Calque de textes : transparent, avec un carré rouge au centre. */
    private function overlay(): UploadedFile
    {
        $path = sys_get_temp_dir().'/'.uniqid('overlay-', true).'.png';
        Image::black(1080, 1920, ['bands' => 4])->cast('uchar')->draw_rect([255, 0, 0, 255], 440, 860, 200, 200, ['fill' => true])->writeToFile($path);

        return new UploadedFile($path, 'overlay-0.png', 'image/png', null, true);
    }

    /**
     * @return list<Story>
     */
    private function stories(): array
    {
        return self::getContainer()->get(StoryRepository::class)->findBy([], ['createdAt' => 'ASC']);
    }

    private function derivatives(): FilesystemOperator
    {
        /** @var FilesystemOperator $storage */
        $storage = self::getContainer()->get('derivatives.storage');

        return $storage;
    }

    /**
     * @param list<string> $command
     */
    private function execute(array $command): string
    {
        $process = new Process($command);
        $process->mustRun();

        return $process->getOutput();
    }

    /**
     * @return array{duration: float, video: array{codec_name: string, width: int, height: int}, audio: ?array{codec_name: string}}
     */
    private function probe(string $file): array
    {
        /** @var array{format: array{duration: string}, streams: list<array{codec_type: string, codec_name: string, width?: int, height?: int}>} $info */
        $info = json_decode($this->execute(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $file]), true, flags: \JSON_THROW_ON_ERROR);
        $video = null;
        $audio = null;
        foreach ($info['streams'] as $stream) {
            if ('video' === $stream['codec_type']) {
                $video = ['codec_name' => $stream['codec_name'], 'width' => $stream['width'] ?? 0, 'height' => $stream['height'] ?? 0];
            } elseif ('audio' === $stream['codec_type']) {
                $audio = ['codec_name' => $stream['codec_name']];
            }
        }
        self::assertNotNull($video);

        return ['duration' => (float) $info['format']['duration'], 'video' => $video, 'audio' => $audio];
    }
}
