<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Story\StickerKind;
use App\Core\Domain\Story\StoryFilter;
use App\Core\Infrastructure\Doctrine\StoryRepository;
use App\Media\Infrastructure\StoryCompositor;
use App\Tests\AppWebTestCase;
use Jcupitt\Vips\Image;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Process\Process;

/**
 * Stickers des stories (emojis, infos, images d'OpenMoji et d'Openverse) et filtres de couleur.
 */
final class StickerTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeOpenverse::reset();
    }

    public function testSearchingStickersGoesThroughTheServer(): void
    {
        $this->client->request('GET', '/stories/stickers/recherche?source=openmoji');
        self::assertResponseRedirects('/connexion', null, 'Réservé aux comptes connectés.');

        $this->login($this->register('camille'));
        $this->client->request('GET', '/stories/stickers/recherche?source=openmoji&q=heart');
        self::assertResponseIsSuccessful();
        $results = $this->results();
        self::assertSame([['source' => 'openmoji', 'ref' => FakeOpenverse::HEART, 'title' => 'red heart', 'animated' => false, 'src' => '/stories/stickers/openmoji/'.FakeOpenverse::HEART.'/apercu', 'file' => '/stories/stickers/openmoji/'.FakeOpenverse::HEART]], $results);

        // Sans recherche : les visages ; les variantes de couleur de peau sont écartées.
        $this->client->request('GET', '/stories/stickers/recherche?source=openmoji');
        self::assertSame(['1F600', FakeOpenverse::HEART], array_column($this->results(), 'ref'));

        $this->client->request('GET', '/stories/stickers/recherche?source=openverse&q=heart');
        $results = $this->results();
        self::assertSame([FakeOpenverse::GIF, FakeOpenverse::PNG], array_column($results, 'ref'), 'Seuls les PNG et GIF.');
        self::assertTrue($results[0]['animated']);
        self::assertStringContainsString('license=cc0%2Cpdm%2Cby%2Cby-sa', implode(' ', FakeOpenverse::$requests), 'Seulement des licences libres.');
        self::assertStringContainsString('category=illustration', implode(' ', FakeOpenverse::$requests), 'Images : des illustrations.');
        $this->client->request('GET', '/stories/stickers/recherche?source=gif&q=heart');
        self::assertStringEndsWith('&extension=gif', (string) end(FakeOpenverse::$requests), 'GIF animés seulement.');

        // Aperçu : la vignette d'Openverse, sans télécharger l'image.
        FakeOpenverse::$requests = [];
        $this->client->request('GET', $results[0]['src']);
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertStringNotContainsString(FakeOpenverse::IMAGES, implode(' ', FakeOpenverse::$requests));

        // Images relayées, réécrites en PNG ou en GIF animé.
        $this->client->request('GET', $results[0]['file']);
        self::assertResponseHeaderSame('Content-Type', 'image/gif');
        $gif = Image::newFromBuffer($this->client->getInternalResponse()->getContent(), '', ['n' => -1]);
        self::assertSame(3, $gif->get('n-pages'));
        $this->client->request('GET', '/stories/stickers/openmoji/'.FakeOpenverse::HEART);
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        $this->client->request('GET', '/stories/stickers/openverse/'.FakeOpenverse::NON_FREE);
        self::assertResponseStatusCodeSame(404, 'Image sous licence non libre refusée.');

        FakeOpenverse::$down = true;
        $this->client->request('GET', '/stories/stickers/recherche?source=openverse&q=sun');
        self::assertSame('Openverse est injoignable pour le moment.', $this->json()['error'] ?? null);
    }

    public function testStickersAndFilterArePublishedAndRendered(): void
    {
        $this->login($this->register('camille'));
        $crawler = $this->client->request('GET', '/stories/nouvelle');
        /** @var array{compose_story: array<string, mixed>} $values */
        $values = $crawler->selectButton('Partager la story')->form()->getPhpValues();
        $values['compose_story']['audience'] = 'public';
        $values['compose_story']['filters'] = 'mono';
        $values['compose_story']['layers'] = json_encode([[
            ['type' => 'sticker', 'kind' => 'emoji', 'content' => '🔥', 'x' => 0.2, 'y' => 0.2],
            ['type' => 'sticker', 'kind' => 'mention', 'content' => 'hugo', 'x' => 0.5, 'y' => 0.3],
            ['type' => 'sticker', 'kind' => 'hashtag', 'content' => '#montagne'],
            ['type' => 'sticker', 'kind' => 'location', 'content' => 'Chamonix'],
            ['type' => 'sticker', 'kind' => 'clock', 'content' => '7h05'],
            // Chemin et crédit venus du navigateur : ignorés, l'image est copiée par le serveur.
            ['type' => 'sticker', 'kind' => 'image', 'source' => 'openmoji', 'ref' => FakeOpenverse::HEART, 'path' => '../../etc/passwd', 'credit' => 'faux', 'x' => 0.8, 'y' => 0.8],
            ['type' => 'sticker', 'kind' => 'image', 'source' => 'openverse', 'ref' => FakeOpenverse::GIF, 'x' => 0.5, 'y' => 0.5, 'size' => 0.2],
            ['type' => 'sticker', 'kind' => 'image', 'source' => 'openverse', 'ref' => FakeOpenverse::NON_FREE],
            ['type' => 'sticker', 'kind' => 'mention', 'content' => 'pas un compte !'],
        ]], \JSON_THROW_ON_ERROR);
        // Photo bleue : en noir et blanc après le filtre.
        $photo = sys_get_temp_dir().'/'.uniqid('photo-', true).'.jpg';
        Image::black(1080, 1920, ['bands' => 3])->add([30, 60, 220])->cast('uchar')->writeToFile($photo);
        $this->client->request('POST', '/stories/nouvelle', $values, ['compose_story' => ['media' => [new UploadedFile($photo, 'photo.jpg', 'image/jpeg', null, true)]]]);
        self::assertResponseRedirects('/');

        $story = self::getContainer()->get(StoryRepository::class)->findAll()[0];
        self::assertSame(StoryFilter::Mono, $story->getFilter());
        $stickers = $story->getLayers()->stickers();
        self::assertSame(['🔥', '@hugo', '#montagne', 'Chamonix', '07:05', '', ''], array_map(static fn (\App\Core\Domain\Story\StorySticker $s): string => $s->content, $stickers), 'Sticker non libre et mention invalide écartés.');
        [$heart, $gif] = [$stickers[5], $stickers[6]];
        self::assertSame(StickerKind::Image, $heart->kind);
        self::assertStringStartsWith('OpenMoji · red heart · CC BY-SA 4.0', (string) $heart->credit);
        self::assertSame('Cœur animé · Lina Morel · CC BY 4.0', $gif->credit);
        self::assertTrue($gif->animated);
        self::assertNotNull($heart->path);
        self::assertStringEndsWith('-sticker-0.png', $heart->path);
        self::assertTrue($this->derivatives()->fileExists($heart->path));
        self::assertSame("@hugo\n#montagne\n📍 Chamonix", $story->getText(), 'Mentions, hashtags et lieu dans la légende.');

        // Visionneuse : filtre CSS, image publique des stickers, crédits ; le chemin de stockage n'est pas exposé.
        $crawler = $this->client->request('GET', '/@camille/stories');
        /** @var array{groups: list<array{stories: list<array{filter: string, credits: list<string>, layers: list<array<string, mixed>>}>}>} $data */
        $data = json_decode((string) $crawler->filter('[data-story-viewer-data-value]')->attr('data-story-viewer-data-value'), true, flags: \JSON_THROW_ON_ERROR);
        $viewed = $data['groups'][0]['stories'][0];
        self::assertSame('grayscale(1) contrast(1.15)', $viewed['filter']);
        self::assertCount(2, $viewed['credits']);
        self::assertSame('/m/'.$heart->path, $viewed['layers'][5]['src']);
        self::assertArrayNotHasKey('path', $viewed['layers'][5]);

        // Rendu à partager : photo en noir et blanc, GIF (rouge) incrusté au centre par le serveur.
        $rendered = $story->getMedia()?->getDerivative(MediaAttachment::DERIVATIVE_STORY);
        self::assertNotNull($rendered);
        $image = Image::newFromBuffer($this->derivatives()->read($rendered));
        [$r, $g, $b] = $image->getpoint(100, 1800);
        self::assertEqualsWithDelta($r, $b, 3, 'Filtre noir et blanc appliqué.');
        self::assertEqualsWithDelta($g, $b, 3);
        [$r, $g] = $image->getpoint(540, 960);
        self::assertGreaterThan(200, $r, 'GIF animé incrusté (première image).');
        self::assertLessThan(40, $g);

        // Les images des stickers partent avec la story.
        $crawler = $this->client->request('GET', '/stories/mes-stories');
        $this->client->submit($crawler->filter('form[action$="/supprimer"]')->form());
        self::assertFalse($this->derivatives()->fileExists($heart->path));
    }

    public function testFiltersMatchTheirCssDefinition(): void
    {
        self::assertSame('none', StoryFilter::Original->css());
        self::assertEquals(['matrix' => [[1.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]], 'offset' => [0.0, 0.0, 0.0]], StoryFilter::Original->transform());
        // contrast(1.3) puis saturate(1.25) sur un gris moyen : gris inchangé.
        $punch = StoryFilter::Punch->transform();
        foreach ([0, 1, 2] as $row) {
            self::assertEqualsWithDelta(0.5, array_sum($punch['matrix'][$row]) * 0.5 + $punch['offset'][$row], 0.0001);
        }
        // Noir et blanc : trois lignes identiques.
        $mono = StoryFilter::Mono->transform()['matrix'];
        self::assertEqualsWithDelta($mono[0], $mono[2], 0.0001);
    }

    public function testAnimatedStickersAndFiltersInAVideo(): void
    {
        $directory = sys_get_temp_dir().'/'.uniqid('stickers-', true);
        mkdir($directory);
        $gif = $directory.'/sticker.gif';
        file_put_contents($gif, new FakeOpenverse()->gif());
        $output = $directory.'/story.mp4';
        $sticker = ['file' => $gif, 'x' => 0.5, 'y' => 0.5, 'size' => 0.3, 'rotation' => 20.0];

        $compositor = new StoryCompositor();
        $compositor->video($this->mp4()->getPathname(), null, null, 2.0, 0, true, $output, StoryFilter::Vintage->transform(), [$sticker]);
        self::assertSame("1080x1920\n", $this->execute(['ffprobe', '-v', 'error', '-select_streams', 'v', '-show_entries', 'stream=width,height', '-of', 'csv=s=x:p=0', $output]));
        $still = $directory.'/still.jpg';
        $compositor->still($this->jpeg(400, 400)->getPathname(), null, $still);
        $music = $directory.'/music.m4a';
        $this->execute(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=duration=3', '-c:a', 'aac', $music]);
        $compositor->stillWithMusic($still, ['path' => $music, 'start' => 0], 2.0, $output, [$sticker]);
        self::assertEqualsWithDelta(2.0, (float) $this->execute(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $output]), 0.2);

        array_map(unlink(...), glob($directory.'/*') ?: []);
        rmdir($directory);
    }

    /**
     * @return list<array{source: string, ref: string, title: string, animated: bool, src: string, file: string}>
     */
    private function results(): array
    {
        /** @var list<array{source: string, ref: string, title: string, animated: bool, src: string, file: string}> $results */
        $results = $this->json()['results'] ?? [];

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($this->client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $data;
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
}
