<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Core\Application\Social\AudienceGroups;
use App\Core\Domain\Media\MediaAttachment;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\Visibility;
use App\Integration\Openverse\Application\MusicLibrary;
use App\Media\Application\PostComposer;
use App\Media\Application\ProcessVideo;
use App\Media\Application\ProcessVideoHandler;
use App\Media\Application\Slideshow\RenderSlideshowVideo;
use App\Media\Application\Slideshow\RenderSlideshowVideoHandler;
use App\Media\Application\Slideshow\SlideshowVideos;
use App\Media\Infrastructure\FfmpegSlideshowRenderer;
use App\Tests\AppWebTestCase;
use App\Tests\Integration\FakeOpenverse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Process\Process;

/**
 * Diaporama de son profil : écran de réglage réservé à l'autrice ou l'auteur, puis lecteur alimenté par les seules
 * publications cochées, dans la période et du type choisis, avec légendes et musiques.
 */
final class SlideshowTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeOpenverse::reset();
    }

    public function testTheSlideshowIsReservedToTheProfileOwner(): void
    {
        $camille = $this->register('camille');
        $this->publish($camille->getAccount(), 'Plage', [$this->jpeg()]);

        $this->client->request('GET', '/@camille/diaporama');
        self::assertResponseRedirects('/connexion', message: 'Un visiteur est invité à se connecter.');

        $this->login($this->register('leo'));
        $this->client->request('GET', '/@camille/diaporama');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/@camille');
        self::assertSelectorNotExists('a[href="/@camille/diaporama"]', 'Pas de bouton sur le profil d’un autre compte.');

        $this->login($camille);
        $this->client->request('GET', '/@camille');
        self::assertSelectorExists('a[href="/@camille/diaporama"]');
        $this->client->request('GET', '/@camille/diaporama');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.help-q[href="/aide/diaporama"]');
    }

    public function testTheSetupListsEveryPostWithMediaChecked(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $beach = $this->publish($account, 'Plage', [$this->jpeg()]);
        $archived = $this->publish($account, 'Ancienne', [$this->jpeg()]);
        $archived->archive(new \DateTimeImmutable());
        self::getContainer()->get(PostComposer::class)->publish($account, 'Juste du texte', []);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $this->client->request('GET', '/@camille/diaporama');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-slideshow-setup-target="post"]'), 'Ni publication archivée, ni publication texte.');
        self::assertSelectorExists(\sprintf('input[type="checkbox"][value="%s"][checked]', $beach->getPublicId()));
        self::assertSelectorExists('form[data-turbo="false"] input[type="hidden"][data-slideshow-setup-target="selection"]');
        self::assertSelectorExists('form .music-picker[data-controller="music-picker"]');
    }

    public function testThePlayerShowsOnlyTheChosenMediaInOrderWithCaptions(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $first = $this->publish($account, "**Plage** au matin\n#été", [$this->jpeg(), $this->jpeg(600, 800)], alt: 'Sable et vagues', date: '2026-06-01 10:00');
        $second = $this->publish($account, 'Montagne', [$this->jpeg()], date: '2026-07-01 10:00');
        $skipped = $this->publish($account, 'Pas celle-ci', [$this->jpeg()], date: '2026-07-02 10:00');
        $outside = $this->publish($account, 'Trop ancienne', [$this->jpeg()], date: '2025-01-01 10:00');
        $other = $this->publish($this->register('leo')->getAccount(), 'Chez Léo', [$this->jpeg()]);

        $data = $this->play([$first, $second, $outside, $other], ['from' => '2026-01-01', 'photoDuration' => '8']);
        $slides = $data['slides'];
        self::assertCount(3, $slides, 'Les deux photos de la première publication, puis la seconde ; ni la décochée, ni celle hors période, ni celle d’un autre compte.');
        self::assertSame([$first->getPublicId(), $first->getPublicId(), $second->getPublicId()], array_column($slides, 'post'), 'Du plus ancien au plus récent.');
        self::assertNotContains($skipped->getPublicId(), array_column($slides, 'post'));
        self::assertSame('image', $slides[0]['type']);
        self::assertEqualsWithDelta(8, $slides[0]['duration'], 0.001);
        self::assertStringEndsWith('.webp', $this->text($slides[0]['src']));
        self::assertSame("Plage au matin\n#été", $slides[0]['caption'], 'Légende en texte brut.');
        self::assertSame('Sable et vagues', $slides[0]['alt']);
        self::assertStringStartsWith('2026-06-01', $this->text($slides[0]['date']));
        self::assertFalse($data['loop']);
        self::assertFalse($data['fill'], 'Photo entière par défaut.');
        self::assertNull($data['music']);
        self::assertSame('/@camille', $data['closeUrl']);
        self::assertEqualsWithDelta(1.2, $data['crossfade'], 0.001);
        self::assertEqualsWithDelta(2, $data['edgeFade'], 0.001);

        $newest = $this->play([$first, $second], ['order' => 'newest', 'allMedia' => false, 'captions' => false, 'loop' => '1', 'framing' => 'fill']);
        self::assertTrue($newest['fill'], 'Écran rempli au choix.');
        self::assertSame([$second->getPublicId(), $first->getPublicId()], array_column($newest['slides'], 'post'), 'Le premier média seulement de chaque publication.');
        self::assertNull($newest['slides'][0]['caption']);
        self::assertNull($newest['slides'][0]['alt']);
        self::assertTrue($newest['loop']);
    }

    public function testTheVisibilityFilterKeepsOnlyTheChosenAudiences(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $public = $this->publish($account, 'Pour tous', [$this->jpeg()]);
        $followers = $this->publish($account, 'Pour les abonnés', [$this->jpeg()]);
        $followers->edit('Pour les abonnés', Visibility::Followers, null, null, new \DateTimeImmutable());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $this->client->request('GET', '/@camille/diaporama');
        self::assertCount(\count(Visibility::cases()) - 1, $crawler->filter('input[type="checkbox"][name="slideshow[visibility][]"][checked]'), 'Toutes les visibilités cochées par défaut, sans « Groupes » pour un compte sans groupe.');
        self::assertSelectorExists(\sprintf('[data-visibility="followers"] input[value="%s"]', $followers->getPublicId()));

        $all = $this->play([$public, $followers]);
        self::assertCount(2, $all['slides']);

        $onlyPublic = $this->play([$public, $followers], ['visibility' => ['public']]);
        self::assertSame([$public->getPublicId()], array_column($onlyPublic['slides'], 'post'), 'La publication réservée aux abonnés est écartée.');
    }

    public function testTheVisibilityFilterListsEachGroup(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $groups = self::getContainer()->get(AudienceGroups::class);
        $friends = $groups->create($account, 'Amis');
        $family = $groups->create($account, 'Famille');
        $public = $this->publish($account, 'Pour tous', [$this->jpeg()]);
        $forFriends = $this->publish($account, 'Pour les amis', [$this->jpeg()]);
        $forFriends->reserveTo([$friends]);
        $forFamily = $this->publish($account, 'Pour la famille', [$this->jpeg()]);
        $forFamily->reserveTo([$family]);
        $forBoth = $this->publish($account, 'Pour les deux', [$this->jpeg()]);
        $forBoth->reserveTo([$friends, $family]);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $this->client->request('GET', '/@camille/diaporama');
        $labels = $crawler->filter('.chip-check')->each(static fn (Crawler $chip): string => trim($chip->text()));
        self::assertSame(['Public', 'Non répertorié', 'Abonnés', 'Groupe : Amis', 'Groupe : Famille', 'Privé'], $labels, 'Un choix par groupe, à la place de « Groupes ».');
        self::assertSelectorExists(\sprintf('input[name="slideshow[visibility][]"][value="group:%s"][checked]', $friends->getPublicId()));
        self::assertSelectorExists(\sprintf('[data-groups="%s"] input[value="%s"]', $friends->getPublicId(), $forFriends->getPublicId()));

        $posts = [$public, $forFriends, $forFamily, $forBoth];
        self::assertCount(4, $this->play($posts)['slides']);

        $onlyFriends = $this->play($posts, ['visibility' => ['group:'.$friends->getPublicId()]]);
        self::assertSame([$forFriends->getPublicId(), $forBoth->getPublicId()], array_column($onlyFriends['slides'], 'post'), 'Les publications réservées aux amis, seuls ou avec la famille.');

        $withoutFamily = $this->play($posts, ['visibility' => ['public', 'group:'.$friends->getPublicId()]]);
        self::assertNotContains($forFamily->getPublicId(), array_column($withoutFamily['slides'], 'post'));
        self::assertCount(3, $withoutFamily['slides']);

        $this->submit($posts, ['visibility' => ['group:inconnu']]);
        self::assertResponseStatusCodeSame(422, 'Le groupe d’un autre compte, ou inexistant, est refusé.');
    }

    public function testTheVideoForTheTvIsRenderedAndStreamedWhileItIsMade(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $photos = $this->publish($account, 'Photos', [$this->jpeg(), $this->jpeg(600, 800)], date: '2026-06-01 10:00');
        $clip = $this->publish($account, 'Vidéo', [$this->mp4()], date: '2026-06-02 10:00');
        foreach ($clip->getMedia() as $media) {
            self::getContainer()->get(ProcessVideoHandler::class)(new ProcessVideo($media->getId()->toRfc4122()));
        }

        $this->submit([$photos, $clip], ['photoDuration' => '3'], '/@camille/diaporama/video');
        self::assertResponseStatusCodeSame(303);
        $page = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/@camille/diaporama/video/[0-9a-f]{32}$#', $page);
        $token = basename($page);

        /** @var InMemoryTransport $queue */
        $queue = self::getContainer()->get('messenger.transport.media');
        $jobs = array_values(array_filter(array_map(static fn (Envelope $e): object => $e->getMessage(), $queue->getSent()), static fn (object $m): bool => $m instanceof RenderSlideshowVideo));
        self::assertCount(1, $jobs, 'Fabrication confiée aux workers « media ».');
        $job = $jobs[0];
        self::assertSame($token, $job->token);
        self::assertSame(['image', 'image', 'video'], array_column($job->slides, 'type'));

        $videos = self::getContainer()->get(SlideshowVideos::class);
        $manifest = $videos->manifest($token);
        self::assertSame('pending', $manifest['status'] ?? null);
        self::assertEquals([0, 3, 6], $manifest['chapters'] ?? null, 'Chaque diapositive commence où la précédente entame son fondu.');

        $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists(\sprintf('[data-slideshow-video-playlist-value="/m/slideshows/%s/index.m3u8"]', $token));
        self::assertSelectorExists('video[playsinline][x-webkit-airplay="allow"]');

        self::getContainer()->get(RenderSlideshowVideoHandler::class)($job);
        $manifest = $videos->manifest($token);
        self::assertSame('ready', $manifest['status'] ?? null);
        $playlist = (string) file_get_contents($videos->directory($token).'/index.m3u8');
        self::assertStringContainsString('#EXT-X-PLAYLIST-TYPE:EVENT', $playlist);
        self::assertStringContainsString('#EXT-X-ENDLIST', $playlist, 'Liste close une fois la vidéo finie.');
        self::assertNotEmpty(glob($videos->directory($token).'/seg*.ts'));

        // Fabrication par lots (ici une diapositive par lot) : même durée, les lots se suivent sans trou.
        $chunked = sys_get_temp_dir().'/'.uniqid('slideshow-', true);
        mkdir($chunked);
        self::getContainer()->get(FfmpegSlideshowRenderer::class)->render($job, $videos->path(...), $chunked, 'index.m3u8', static fn (): bool => true, chunk: 1);
        $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $chunked.'/index.m3u8']);
        $probe->mustRun();
        self::assertIsNumeric($manifest['duration'] ?? null);
        self::assertEqualsWithDelta((float) $manifest['duration'], (float) trim($probe->getOutput()), 0.25);
        new Filesystem()->remove($chunked);

        // Une nouvelle vidéo remplace la précédente ; un autre compte ne voit pas la page.
        $this->submit([$photos], ['photoDuration' => '3'], '/@camille/diaporama/video');
        self::assertFalse($videos->exists($token), 'Une seule vidéo à la fois par compte.');
        $newest = basename((string) $this->client->getResponse()->headers->get('Location'));
        $this->login($this->register('leo'));
        $this->client->request('GET', '/@camille/diaporama/video/'.$newest);
        self::assertResponseStatusCodeSame(404);

        // Supprimée après quelques heures.
        $videos->update($newest, ['expiresAt' => time() - 1]);
        self::assertSame(1, $videos->purge());
        self::assertFalse($videos->exists($newest));
    }

    public function testTheSlideshowIsPlayedByATvBrowserAndControlledFromThePhone(): void
    {
        // Le téléviseur, sans compte, affiche un code.
        $screen = $this->openScreen();
        self::assertSame(['status' => 'waiting'], $this->json('GET', $screen['status']));

        $camille = $this->login($this->register('camille'));
        $photos = $this->publish($camille->getAccount(), 'Photos', [$this->jpeg(), $this->jpeg(600, 800)], date: '2026-06-01 10:00');
        $this->submit([$photos], [], '/@camille/diaporama/televiseur');
        self::assertResponseStatusCodeSame(303);
        $remote = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/@camille/diaporama/televiseur/[0-9a-f]{32}$#', $remote);

        // Mauvais code, puis le bon (espaces tolérés) : le téléphone devient la télécommande.
        $crawler = $this->client->request('GET', $remote);
        self::assertSelectorTextContains('.tv-steps-phone', '/tv');
        $this->client->submit($crawler->selectButton('Relier')->form(['code' => '000000' === $screen['code'] ? '111111' : '000000']));
        self::assertResponseRedirects($remote);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.error', 'Ce code ne correspond à aucun téléviseur');
        $this->client->submit($crawler->selectButton('Relier')->form(['code' => substr($screen['code'], 0, 3).' '.substr($screen['code'], 3)]));
        $crawler = $this->client->followRedirect();
        $control = $crawler->filter('[data-controller="slideshow-remote"]');
        self::assertCount(1, $control);
        self::assertSame(['status' => 'paired'], $this->json('GET', $screen['status']));

        // Le téléviseur joue le diaporama complet ; le quitter ramène à l'écran d'attente.
        $crawler = $this->client->request('GET', $screen['play']);
        $player = $crawler->filter('#tv[data-mode="play"]');
        self::assertCount(1, $player);
        self::assertCount(1, $crawler->filter('script[src*="socialize_tv"]'), 'Lecteur autonome, pour les navigateurs anciens des téléviseurs.');
        self::assertCount(0, $crawler->filter('script[type="importmap"]'));
        /** @var array{slides: list<mixed>, closeUrl: string} $data */
        $data = json_decode((string) $player->attr('data-slideshow'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(2, $data['slides']);
        self::assertSame('/tv', $data['closeUrl']);
        $commands = (string) $player->attr('data-commands');

        // Commandes du téléphone, lues par le téléviseur ; état du téléviseur, lu par le téléphone.
        $command = (string) $control->attr('data-slideshow-remote-command-value');
        $csrf = (string) $control->attr('data-slideshow-remote-csrf-value');
        $this->client->request('POST', $command, ['action' => 'start', '_token' => $csrf]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('POST', $command, ['action' => 'next', '_token' => $csrf]);
        $this->client->request('POST', $command, ['action' => 'effacer', '_token' => $csrf]);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', $command, ['action' => 'next', '_token' => 'faux']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(['commands' => [['seq' => 1, 'action' => 'start'], ['seq' => 2, 'action' => 'next']]], $this->json('GET', $commands.'?apres=0'));
        self::assertSame(['commands' => []], $this->json('GET', $commands.'?apres=2'));

        $this->client->request('POST', (string) $player->attr('data-state'), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['index' => 1, 'total' => 2, 'started' => true, 'playing' => true, 'paused' => false, 'ended' => false, 'muted' => false, 'seq' => 2], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(204);
        $state = $this->json('GET', (string) $control->attr('data-slideshow-remote-state-value'));
        self::assertTrue($state['paired']);
        self::assertIsArray($state['state']);
        self::assertSame(1, $state['state']['index']);
        self::assertTrue($state['state']['started']);

        // Relié à un autre téléviseur : le premier n'a plus accès au diaporama.
        $other = $this->openScreen();
        $crawler = $this->client->request('GET', $remote);
        $this->client->submit($crawler->selectButton('Relier')->form(['code' => $other['code']]));
        $this->client->request('GET', $commands.'?apres=0');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $screen['play']);
        self::assertResponseRedirects('/tv');
        self::assertSame(['status' => 'paired'], $this->json('GET', $other['status']));

        // La télécommande est réservée à son autrice.
        $this->login($this->register('leo'));
        $this->client->request('GET', $remote);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Écran d'attente d'un téléviseur : code affiché, adresses d'attente et du lecteur.
     *
     * @return array{code: string, status: string, play: string}
     */
    private function openScreen(): array
    {
        $crawler = $this->client->request('GET', '/tv');
        self::assertResponseIsSuccessful();
        $pair = $crawler->filter('#tv[data-mode="pair"]');
        $code = str_replace(' ', '', $crawler->filter('.tv-code')->text());
        self::assertMatchesRegularExpression('/^\d{6}$/', $code);

        return ['code' => $code, 'status' => (string) $pair->attr('data-status'), 'play' => (string) $pair->attr('data-play')];
    }

    /**
     * @return array<mixed>
     */
    private function json(string $method, string $url): array
    {
        $this->client->request($method, $url);
        self::assertResponseIsSuccessful();

        $json = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        return $json;
    }

    public function testVideosKnowWhetherTheyHaveTheirOwnSound(): void
    {
        $camille = $this->login($this->register('camille'));
        $post = $this->publish($camille->getAccount(), 'Vidéos', [$this->mp4('son.mp4'), $this->mp4('muette.mp4', sound: false), $this->jpeg()]);
        foreach ($post->getMedia() as $media) {
            if ($media->isVideo()) {
                self::getContainer()->get(ProcessVideoHandler::class)(new ProcessVideo($media->getId()->toRfc4122()));
            }
        }
        $media = $this->reload($post)->getMedia();
        self::assertTrue($media->get(0)?->hasAudio(), 'Son de l’original relevé avant la conversion.');
        self::assertFalse($media->get(1)?->hasAudio(), 'La piste muette ajoutée à la conversion ne compte pas.');

        // Vidéos publiées avant le relevé du son : il est relevé à la préparation du diaporama, et gardé.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('UPDATE media_attachments SET has_audio = NULL');
        $em->clear();
        $videos = $this->play([$post], ['media' => 'videos']);
        self::assertFalse($this->reload($post)->getMedia()->get(1)?->hasAudio(), 'Relevé gardé en base.');
        self::assertSame(['video', 'video'], array_column($videos['slides'], 'type'));
        self::assertSame([true, false], array_column($videos['slides'], 'sound'));
        self::assertStringEndsWith('-video.mp4', $this->text($videos['slides'][0]['src']));
        self::assertStringEndsWith('.webp', $this->text($videos['slides'][0]['poster']));

        self::assertSame(['image'], array_column($this->play([$post], ['media' => 'photos'])['slides'], 'type'));
    }

    public function testDetectingTheSoundOfVideosPublishedBefore(): void
    {
        $camille = $this->register('camille');
        $post = $this->publish($camille->getAccount(), 'Vidéo', [$this->mp4('muette.mp4', sound: false)]);
        $video = $post->getMedia()->get(0);
        self::assertInstanceOf(MediaAttachment::class, $video);
        self::getContainer()->get(ProcessVideoHandler::class)(new ProcessVideo($video->getId()->toRfc4122()));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement('UPDATE media_attachments SET has_audio = NULL');
        $em->clear();

        $tester = $this->command('app:media:detect-audio');
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1 vidéo vérifiée', $tester->getDisplay());
        self::assertFalse($this->reload($post)->getMedia()->get(0)?->hasAudio());

        $again = $this->command('app:media:detect-audio');
        $again->assertCommandIsSuccessful();
        self::assertStringContainsString('0 vidéo vérifiée', $again->getDisplay(), 'Relancée, elle ne refait rien.');
    }

    public function testBackgroundAndPostMusicArePlayed(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $music = self::getContainer()->get(MusicLibrary::class);
        $withMusic = self::getContainer()->get(PostComposer::class)->publish($account, 'Avec musique', [['file' => $this->jpeg(), 'alt' => null]], music: $music->choice(FakeOpenverse::ROCK, 0));
        $plain = $this->publish($account, 'Sans musique', [$this->jpeg()]);

        $data = $this->play([$withMusic, $plain], ['music' => ['track' => FakeOpenverse::PIANO, 'start' => '5']]);
        self::assertIsArray($data['music'], 'Musique de fond copiée sur l’instance.');
        self::assertStringStartsWith('/m/', $this->text($data['music']['src']));
        self::assertSame(5, $data['music']['start']);
        self::assertStringContainsString('Piano du matin', $this->text($data['music']['credit']));
        self::assertIsArray($data['slides'][0]['music'], 'Musique propre à la publication.');
        self::assertStringContainsString('Route 66', $this->text($data['slides'][0]['music']['credit']));
        self::assertNull($data['slides'][1]['music']);

        $without = $this->play([$withMusic], ['postMusic' => false]);
        self::assertNull($without['slides'][0]['music']);
    }

    public function testNothingToShowKeepsTheSetupWithAnError(): void
    {
        $camille = $this->login($this->register('camille'));
        $this->publish($camille->getAccount(), 'Plage', [$this->jpeg()]);

        $crawler = $this->submit([]);
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.form-errors', 'Aucune photo ni vidéo ne correspond à ces réglages');
        self::assertCount(0, $crawler->filter('[data-controller="slideshow"]'));
    }

    /**
     * @param list<\Symfony\Component\HttpFoundation\File\UploadedFile> $files
     */
    private function publish(\App\Core\Domain\Account\Account $account, string $caption, array $files, ?string $alt = null, ?string $date = null): Post
    {
        $post = self::getContainer()->get(PostComposer::class)->publish($account, $caption, array_map(static fn (\Symfony\Component\HttpFoundation\File\UploadedFile $file): array => ['file' => $file, 'alt' => $alt], $files));
        if (null !== $date) {
            $post->redate(new \DateTimeImmutable($date));
            self::getContainer()->get(EntityManagerInterface::class)->flush();
        }

        return $post;
    }

    private function reload(Post $post): Post
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $fresh = $em->find(Post::class, $post->getId());
        self::assertInstanceOf(Post::class, $fresh);

        return $fresh;
    }

    /**
     * @param list<Post>           $posts
     * @param array<string, mixed> $settings
     *
     * @return array{slides: list<array<string, mixed>>, music: ?array<string, mixed>, loop: bool, fill: bool, closeUrl: string, crossfade: float, edgeFade: float}
     */
    private function play(array $posts, array $settings = []): array
    {
        $crawler = $this->submit($posts, $settings);
        self::assertResponseIsSuccessful();
        $player = $crawler->filter('[data-controller="slideshow"]');
        self::assertCount(1, $player);

        /** @var array{slides: list<array<string, mixed>>, music: ?array<string, mixed>, loop: bool, fill: bool, closeUrl: string, crossfade: float, edgeFade: float} $data */
        $data = json_decode((string) $player->attr('data-slideshow-data-value'), true, flags: \JSON_THROW_ON_ERROR);

        return $data;
    }

    /**
     * @param list<Post>           $posts
     * @param array<string, mixed> $settings
     */
    private function submit(array $posts, array $settings = [], string $action = '/@camille/diaporama'): Crawler
    {
        $crawler = $this->client->request('GET', '/@camille/diaporama');
        /** @var array{slideshow: array<string, mixed>} $values */
        $values = $crawler->selectButton('Lancer le diaporama')->form()->getPhpValues();
        $values['slideshow']['posts'] = implode(',', array_map(static fn (Post $post): string => $post->getPublicId(), $posts));
        foreach ($settings as $name => $value) {
            if (false === $value) {
                unset($values['slideshow'][$name]);
            } else {
                $values['slideshow'][$name] = $value;
            }
        }

        return $this->client->request('POST', $action, $values);
    }

    private function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function command(string $name): \Symfony\Component\Console\Tester\CommandTester
    {
        $application = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel ?? self::bootKernel());
        $tester = new \Symfony\Component\Console\Tester\CommandTester($application->find($name));
        $tester->execute([]);

        return $tester;
    }
}
