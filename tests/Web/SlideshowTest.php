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

    public function testTheSetupIsOfferedInTheCreateMenuNotOnTheProfile(): void
    {
        $camille = $this->register('camille');
        $this->publish($camille->getAccount(), 'Plage', [$this->jpeg()]);

        $this->client->request('GET', '/diaporamas/nouveau');
        self::assertResponseRedirects('/connexion', message: 'Un visiteur est invité à se connecter.');

        $this->login($camille);
        $crawler = $this->client->request('GET', '/@camille');
        self::assertSelectorNotExists('a[href="/@camille/diaporama"]', 'Plus de bouton sur le profil.');
        self::assertSelectorExists('#create-menu a.opt[href="/diaporamas/nouveau"]', 'Créer › Diaporama.');
        self::assertCount(0, $crawler->filter('a.nav[href="/diaporamas"]'), 'Pas de menu Diaporamas sans diaporama enregistré ni partagé.');
        $this->client->request('GET', '/diaporamas/nouveau');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.help-q[href="/aide/diaporama"]');

        $this->client->request('GET', '/@camille/diaporama');
        self::assertResponseRedirects('/diaporamas/nouveau', 301, 'L’ancienne adresse mène au nouvel écran.');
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

        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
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
        self::assertSame('/diaporamas/nouveau', $data['closeUrl'], 'En quittant, retour à l’écran de réglage.');
        self::assertEqualsWithDelta(1.2, $data['crossfade'], 0.001);
        self::assertEqualsWithDelta(2, $data['edgeFade'], 0.001);
        self::assertSelectorExists('.ss-bar [data-action="slideshow#next"] + [data-action="slideshow#toggleStrip"][aria-controls="ss-strip"]', 'Bouton des miniatures à droite de « Suivante ».');
        $thumbs = $this->client->getCrawler()->filter('#ss-strip[hidden] [data-action="slideshow#pick"]');
        self::assertCount(3, $thumbs, 'Une miniature par photo ou vidéo, bande fermée au départ.');
        self::assertSame(['0', '1', '2'], $thumbs->each(static fn (Crawler $thumb): string => (string) $thumb->attr('data-slideshow-index-param')));
        self::assertSame($slides[2]['thumb'], $thumbs->eq(2)->filter('img')->attr('src'));

        $newest = $this->play([$first, $second], ['order' => 'newest', 'allMedia' => false, 'captions' => false, 'loop' => '1', 'framing' => 'fill']);
        self::assertTrue($newest['fill'], 'Écran rempli au choix.');
        self::assertSame([$second->getPublicId(), $first->getPublicId()], array_column($newest['slides'], 'post'), 'Le premier média seulement de chaque publication.');
        self::assertNull($newest['slides'][0]['caption']);
        self::assertNull($newest['slides'][0]['alt']);
        self::assertTrue($newest['loop']);
    }

    public function testLeavingThePlayerBringsBackTheSettingsOfTheLaunch(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $kept = $this->publish($account, 'Plage', [$this->jpeg()], date: '2026-06-01 10:00');
        $skipped = $this->publish($account, 'Montagne', [$this->jpeg()], date: '2026-07-01 10:00');

        $this->play([$kept], ['from' => '2026-05-01', 'to' => '2026-08-31', 'photoDuration' => '9', 'order' => 'random', 'media' => 'photos', 'framing' => 'fill', 'visibility' => ['public'], 'captions' => false, 'loop' => '1']);
        self::assertSelectorExists('[data-slideshow-target="end"] a[href="/diaporamas/nouveau"]', 'Modifier les réglages.');
        self::assertSelectorExists('[data-slideshow-target="end"] a[href="/@camille"]', 'Retour au profil, sans diaporama enregistré.');

        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
        self::assertResponseIsSuccessful();
        self::assertSame('2026-05-01', $crawler->filter('#slideshow_from')->attr('value'));
        self::assertSame('2026-08-31', $crawler->filter('#slideshow_to')->attr('value'));
        self::assertSame('9', $crawler->filter('#slideshow_photoDuration')->attr('value'));
        self::assertSelectorExists('#slideshow_order option[value="random"][selected]');
        self::assertSelectorExists('input[name="slideshow[media]"][value="photos"][checked]');
        self::assertSelectorExists('input[name="slideshow[framing]"][value="fill"][checked]');
        self::assertSame(['public'], $crawler->filter('input[name="slideshow[visibility][]"][checked]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        self::assertSelectorNotExists('#slideshow_captions[checked]');
        self::assertSelectorExists('#slideshow_loop[checked]');
        self::assertSelectorExists(\sprintf('input[type="checkbox"][value="%s"][checked]', $kept->getPublicId()));
        self::assertSelectorNotExists(\sprintf('input[type="checkbox"][value="%s"][checked]', $skipped->getPublicId()), 'La publication décochée le reste.');
    }

    public function testTheVisibilityFilterKeepsOnlyTheChosenAudiences(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $public = $this->publish($account, 'Pour tous', [$this->jpeg()]);
        $followers = $this->publish($account, 'Pour les abonnés', [$this->jpeg()]);
        $followers->edit('Pour les abonnés', Visibility::Followers, null, null, new \DateTimeImmutable());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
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

        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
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

        $this->submit([$photos, $clip], ['photoDuration' => '3'], '/diaporamas/video');
        self::assertResponseStatusCodeSame(303);
        $page = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/diaporamas/video/[0-9a-f]{32}$#', $page);
        $token = basename($page);

        /** @var InMemoryTransport $queue */
        $queue = self::getContainer()->get('messenger.transport.media');
        $jobs = array_values(array_filter(array_map(static fn (Envelope $e): object => $e->getMessage(), $queue->getSent()), static fn (object $m): bool => $m instanceof RenderSlideshowVideo));
        self::assertCount(1, $jobs, 'Fabrication confiée aux workers « media ».');
        $job = $jobs[0];
        self::assertSame($token, $job->token);
        self::assertSame(['image', 'image', 'video'], array_column($job->slides, 'type'));
        // Cadrage et légendes repris des réglages (photo entière, légendes : par défaut).
        self::assertFalse($job->fill);
        self::assertSame(['Photos', 'Photos', 'Vidéo'], array_column($job->slides, 'caption'));
        $clipDate = (string) new \IntlDateFormatter('fr_FR', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE)->format($this->reload($clip)->getPublishedAt());
        self::assertSame(['1 juin 2026', '1 juin 2026', $clipDate], array_column($job->slides, 'meta'));

        $videos = self::getContainer()->get(SlideshowVideos::class);
        $manifest = $videos->manifest($token);
        self::assertSame('pending', $manifest['status'] ?? null);
        self::assertEquals([0, 3, 6], $manifest['chapters'] ?? null, 'Chaque diapositive commence où la précédente entame son fondu.');

        // Écran de choix, puis un écran par mode, sur la même vidéo.
        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertSame([$page.'/airplay', $page.'/hdmi'], $crawler->filter('a.sv-choice')->each(static fn (Crawler $a): string => (string) $a->attr('href')));

        // AirPlay : lecture et pause seulement, choix du téléviseur, carrousel (une miniature par diapositive).
        $crawler = $this->client->request('GET', $page.'/airplay');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists(\sprintf('[data-slideshow-video-mode-value="airplay"][data-slideshow-video-playlist-value="/m/slideshows/%s/index.m3u8"]', $token));
        self::assertSelectorExists('video[playsinline][x-webkit-airplay="allow"]');
        self::assertSelectorExists('[data-action="slideshow-video#airplay"]');
        self::assertCount(0, $crawler->filter('[data-action~="slideshow-video#next"], [data-action~="slideshow-video#prev"]'));
        self::assertCount(3, $crawler->filter('.sv-thumb img[src^="/m/"]'));
        self::assertSame($page.'/hdmi', $crawler->filter('a[data-action="slideshow-video#switchMode"]')->attr('href'));

        // HDMI : commandes de la vidéo elle-même (pas de boutons en double), jamais en AirPlay ; plein écran ; reprise à
        // la diapositive d'où l'on vient (`a`).
        $crawler = $this->client->request('GET', $page.'/hdmi?a=2');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-slideshow-video-mode-value="hdmi"][data-slideshow-video-start-value="2"]');
        self::assertSelectorExists('video[controls]');
        self::assertSelectorNotExists('video[x-webkit-airplay="deny"]');
        self::assertSelectorExists('[data-slideshow-video-target="stillWireless"][hidden]');
        self::assertSelectorExists('[data-slideshow-video-resume-value="true"]');
        self::assertCount(0, $crawler->filter('[data-action~="slideshow-video#next"], [data-action~="slideshow-video#prev"], [data-action~="slideshow-video#toggle"]'));
        self::assertSelectorExists('[data-action="slideshow-video#fullscreen"]');
        self::assertCount(3, $crawler->filter('.sv-thumb'));
        $this->client->request('GET', $page.'/chromecast');
        self::assertResponseStatusCodeSame(404);

        self::getContainer()->get(RenderSlideshowVideoHandler::class)($job);
        $manifest = $videos->manifest($token);
        self::assertSame('ready', $manifest['status'] ?? null);
        $playlist = (string) file_get_contents($videos->directory($token).'/index.m3u8');
        self::assertStringContainsString('#EXT-X-PLAYLIST-TYPE:EVENT', $playlist);
        self::assertStringContainsString('#EXT-X-ENDLIST', $playlist, 'Liste close une fois la vidéo finie.');
        self::assertNotEmpty(glob($videos->directory($token).'/seg*.ts'));
        // AirPlay : liste qui commence au segment où commence la 2e diapositive (3 s → segment de 2 à 4 s).
        $this->client->request('GET', '/diaporama-video/'.$token.'/1.m3u8');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/vnd.apple.mpegurl');
        self::assertResponseHeaderSame('X-Playlist-Offset', '2');
        $from = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString("#EXT-X-MEDIA-SEQUENCE:1\n#EXTINF:2.000000,\n/m/slideshows/".$token.'/seg00001.ts', $from);
        self::assertStringNotContainsString('seg00000.ts', $from);
        self::assertStringEndsWith("#EXT-X-ENDLIST\n", $from);
        $this->client->request('GET', '/diaporama-video/'.$token.'/9.m3u8');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/diaporama-video/'.str_repeat('0', 32).'/0.m3u8');
        self::assertResponseStatusCodeSame(404);

        // Légendes incrustées : une par publication (les deux photos à la suite gardent la même), date en plus petit.
        // Dessinées en images (emojis en couleur compris), incrustées dans les lots.
        $captions = self::getContainer()->get(FfmpegSlideshowRenderer::class)->captions($job, \App\Media\Application\Slideshow\SlideshowTimeline::of($job->slides, $job->crossfade));
        // La vidéo finale, plus courte que le fondu au noir, n'a pas le temps d'afficher la sienne.
        self::assertCount(1, $captions);
        self::assertSame(['start' => 2.0, 'end' => 6.6, 'caption' => 'Photos', 'meta' => '1 juin 2026'], array_map(static fn (mixed $v): mixed => \is_float($v) ? round($v, 2) : $v, $captions[0]));
        $image = getimagesize($videos->directory($token).'/'.\sprintf(FfmpegSlideshowRenderer::CAPTION_FILE, 1));
        self::assertIsArray($image);
        self::assertSame('image/png', $image['mime']);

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
        $this->submit([$photos], ['photoDuration' => '3', 'framing' => 'fill', 'captions' => false], '/diaporamas/video');
        self::assertFalse($videos->exists($token), 'Une seule vidéo à la fois par compte.');
        /** @var InMemoryTransport $queue */
        $queue = self::getContainer()->get('messenger.transport.media');
        $sent = $queue->getSent();
        self::assertNotEmpty($sent);
        $last = array_last($sent)->getMessage();
        self::assertInstanceOf(RenderSlideshowVideo::class, $last);
        self::assertTrue($last->fill, 'Écran rempli.');
        self::assertSame([null, null], array_column($last->slides, 'caption'), 'Sans légendes.');
        self::assertSame([], self::getContainer()->get(FfmpegSlideshowRenderer::class)->captions($last, \App\Media\Application\Slideshow\SlideshowTimeline::of($last->slides, $last->crossfade)));
        $newest = basename((string) $this->client->getResponse()->headers->get('Location'));
        $this->login($this->register('leo'));
        $this->client->request('GET', '/diaporamas/video/'.$newest);
        self::assertResponseStatusCodeSame(404);

        // Supprimée après quelques heures.
        $videos->update($newest, ['expiresAt' => time() - 1]);
        self::assertSame(1, $videos->purge());
        self::assertFalse($videos->exists($newest));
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
    private function submit(array $posts, array $settings = [], string $action = '/diaporamas/nouveau'): Crawler
    {
        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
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
