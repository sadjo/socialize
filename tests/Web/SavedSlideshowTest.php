<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\Visibility;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Domain\Slideshow\SlideshowShare;
use App\Core\Infrastructure\Doctrine\SlideshowRepository;
use App\Core\Infrastructure\Doctrine\SlideshowShareRepository;
use App\Media\Application\PostComposer;
use App\Tests\AppWebTestCase;
use App\Tests\Federation\FakeFediverse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Écran Diaporamas : diaporamas enregistrés depuis Créer › Diaporama, relancés tels quels, partagés avec des comptes
 * d'ici (onglet « Partagés avec moi », notification) ou du fédivers (message privé avec un lien à clé).
 */
final class SavedSlideshowTest extends AppWebTestCase
{
    public function testSavingASlideshowAddsTheMenuAndKeepsItsSettings(): void
    {
        $camille = $this->login($this->register('camille'));
        $account = $camille->getAccount();
        $beach = $this->publish($account, 'Plage', date: '2026-06-01 10:00');
        $mountain = $this->publish($account, 'Montagne', date: '2026-07-01 10:00');
        $skipped = $this->publish($account, 'Pas celle-ci', date: '2026-07-02 10:00');

        $crawler = $this->submit([$beach, $mountain], ['from' => '2026-05-01', 'photoDuration' => '9', 'order' => 'newest'], save: true);
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.slideshow-save', 'Donnez un titre au diaporama pour l’enregistrer.');
        self::assertCount(0, $crawler->filter('[data-controller="slideshow"]'));

        $this->submit([$beach, $mountain], ['title' => '  Été   2026 ', 'from' => '2026-05-01', 'photoDuration' => '9', 'order' => 'newest'], save: true);
        self::assertResponseRedirects('/diaporamas');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Diaporama « Été 2026 » enregistré.', $crawler->text());
        self::assertCount(1, $crawler->filter('nav.side a.nav[href="/diaporamas"]'), 'Menu Diaporamas, sous Créer.');
        self::assertCount(1, $crawler->filter('.ptabs a'), 'Seulement l’onglet « Mes diaporamas ».');
        self::assertStringContainsString('Mes diaporamas', $crawler->filter('.ptabs a')->text());
        self::assertStringContainsString('2 publications', $crawler->filter('.slideshow-list li')->text());

        $slideshow = $this->slideshow('Été 2026');
        self::assertSame('2026-05-01', $slideshow->getSettings()['from']);

        // Le nouveau diaporama repart de zéro ; le diaporama enregistré garde ses réglages.
        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
        self::assertSame('', (string) $crawler->filter('#slideshow_from')->attr('value'));
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId());
        self::assertResponseIsSuccessful();
        self::assertSame('Été 2026', $crawler->filter('#slideshow_title')->attr('value'));
        self::assertSame('2026-05-01', $crawler->filter('#slideshow_from')->attr('value'));
        self::assertSame('9', $crawler->filter('#slideshow_photoDuration')->attr('value'));
        self::assertSelectorExists('#slideshow_order option[value="newest"][selected]');
        self::assertSelectorExists(\sprintf('input[type="checkbox"][value="%s"][checked]', $beach->getPublicId()));
        self::assertSelectorNotExists(\sprintf('input[type="checkbox"][value="%s"][checked]', $skipped->getPublicId()));

        $data = $this->player('/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertSame([$mountain->getPublicId(), $beach->getPublicId()], array_column($data['slides'], 'post'), 'Réglages enregistrés : du plus récent au plus ancien.');
        self::assertSame('Été 2026', $data['title']);
        self::assertSame('/diaporamas', $data['closeUrl']);
        self::assertSelectorExists(\sprintf('[data-slideshow-target="end"] a[href="/diaporamas/%s"]', $slideshow->getPublicId()), 'Modifier les réglages.');

        // Modifié depuis son écran : mis à jour, pas dupliqué.
        $this->submit([$beach], ['title' => 'Plage seulement'], save: true, url: '/diaporamas/'.$slideshow->getPublicId());
        self::assertResponseRedirects('/diaporamas');
        self::assertCount(1, self::getContainer()->get(SlideshowRepository::class)->findAll());
        $data = $this->player('/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertSame([$beach->getPublicId()], array_column($data['slides'], 'post'));
        self::assertSame('Plage seulement', $data['title']);

        // Supprimé : le menu disparaît.
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId());
        $this->client->submit($this->client->getCrawler()->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/diaporamas');
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('a.nav[href="/diaporamas"]'));
        self::assertSame([], self::getContainer()->get(SlideshowRepository::class)->findAll());
    }

    public function testASlideshowIsDeletedFromTheList(): void
    {
        $camille = $this->register('camille');
        $leo = $this->register('leo');
        $photo = $this->publish($camille->getAccount(), 'Plage');
        $summer = $this->saved($camille, [$photo], 'Été');
        $this->saved($camille, [$photo], 'Hiver');

        // Le diaporama d'un autre compte ne se supprime pas.
        $this->login($leo);
        $this->client->request('POST', '/diaporamas/'.$summer->getPublicId().'/supprimer');
        self::assertResponseStatusCodeSame(404);

        $this->login($camille);
        $crawler = $this->client->request('GET', '/diaporamas');
        self::assertCount(2, $crawler->filter('.slideshow-list li form[data-turbo-confirm] button.danger'), 'Un bouton Supprimer, avec confirmation, par diaporama.');
        $form = $crawler->filter(\sprintf('.slideshow-list form[action="/diaporamas/%s/supprimer"]', $summer->getPublicId()));
        self::assertStringContainsString('« Été »', (string) $form->attr('data-turbo-confirm'));
        $this->client->submit($form->selectButton('Supprimer')->form());
        self::assertResponseRedirects('/diaporamas');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Diaporama « Été » supprimé.', $crawler->text());
        self::assertCount(1, $crawler->filter('.slideshow-list li'));
        self::assertStringContainsString('Hiver', $crawler->filter('.slideshow-list li')->text());
        self::assertSame(['Hiver'], array_map(static fn (Slideshow $s): string => $s->getTitle(), self::getContainer()->get(SlideshowRepository::class)->findAll()));
    }

    public function testASharedSlideshowIsRemovedFromTheRecipientList(): void
    {
        $camille = $this->register('camille');
        $leo = $this->register('leo');
        $hugo = $this->register('hugo');
        $photo = $this->publish($camille->getAccount(), 'Plage');
        $slideshow = $this->saved($camille, [$photo], 'Vacances');
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/partage');
        $this->client->submit($crawler->selectButton('Partager')->form(['slideshow_share[account]' => '@leo']));

        // Un compte à qui il n'est pas partagé ne peut rien retirer.
        $this->login($hugo);
        $this->client->request('POST', '/diaporamas/'.$slideshow->getPublicId().'/retirer');
        self::assertResponseStatusCodeSame(404);

        $this->login($leo);
        $crawler = $this->client->request('GET', '/diaporamas?onglet=partages');
        $form = $crawler->filter(\sprintf('.slideshow-list form[action="/diaporamas/%s/retirer"][data-turbo-confirm]', $slideshow->getPublicId()));
        self::assertStringContainsString('« Vacances »', (string) $form->attr('data-turbo-confirm'));
        $this->client->submit($form->selectButton('Retirer de ma liste')->form());
        self::assertResponseRedirects('/diaporamas?onglet=partages');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Diaporama « Vacances » retiré de votre liste.', $crawler->text());
        self::assertCount(0, $crawler->filter('.slideshow-list li'));
        self::assertCount(0, $crawler->filter('a.nav[href="/diaporamas"]'), 'Plus rien à voir : le menu disparaît.');
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertResponseStatusCodeSame(404);

        // Le diaporama reste à Camille, sans partage.
        $this->login($camille);
        $crawler = $this->client->request('GET', '/diaporamas');
        self::assertStringContainsString('Vacances', $crawler->filter('.slideshow-list li')->text());
        self::assertStringNotContainsString('partagé avec', $crawler->filter('.slideshow-list li')->text());
    }

    public function testASlideshowSharedWithALocalAccount(): void
    {
        $camille = $this->register('camille');
        $leo = $this->register('leo');
        $this->register('hugo');
        $private = $this->publish($camille->getAccount(), 'Juste pour moi', visibility: Visibility::Private);
        $slideshow = $this->saved($camille, [$private], 'Souvenirs');

        $this->login($leo);
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertResponseStatusCodeSame(404, 'Pas encore partagé.');
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('a.nav[href="/diaporamas"]'));

        $this->login($camille);
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/partage');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('toutes', $crawler->filter('.card')->first()->text(), 'Prévient que tout le diaporama sera visible.');
        self::assertSelectorExists('input#slideshow_share_account[data-controller="mention"][data-mention-url-value="/mentions/suggestions"][data-mention-instagram-value="false"]', 'Suggestions de comptes comme pour les mentions, sans Instagram.');
        self::assertSelectorNotExists('datalist');
        $this->client->submit($crawler->selectButton('Partager')->form(['slideshow_share[account]' => '@personne']));
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.field-errors', 'Le compte @personne n’existe pas sur cette instance.');
        $this->client->submit($this->client->getCrawler()->selectButton('Partager')->form(['slideshow_share[account]' => '@camille']));
        self::assertSelectorTextContains('.field-errors', 'déjà le vôtre');
        $this->client->submit($this->client->getCrawler()->selectButton('Partager')->form(['slideshow_share[account]' => '@leo']));
        self::assertResponseRedirects('/diaporamas/'.$slideshow->getPublicId().'/partage');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('@leo', $crawler->filter('.group-list')->text());

        // Léo : menu, onglet « Partagés avec moi », notification, et toutes les photos, même privées.
        $this->login($leo);
        $crawler = $this->client->request('GET', '/diaporamas');
        self::assertCount(1, $crawler->filter('nav.side a.nav[href="/diaporamas"]'));
        self::assertSame(['/diaporamas?onglet=partages'], $crawler->filter('.ptabs a')->each(static fn (Crawler $a): ?string => $a->attr('href')), 'Seulement l’onglet des diaporamas partagés.');
        self::assertStringContainsString('Souvenirs', $crawler->filter('.slideshow-list')->text());
        self::assertStringContainsString('Partagé par Camille', $crawler->filter('.slideshow-list')->text());
        $crawler = $this->client->request('GET', '/notifications');
        self::assertStringContainsString('vous a partagé le diaporama « Souvenirs »', $crawler->filter('.notifs')->text());
        $this->client->submit($crawler->filter('.notif-open')->form());
        self::assertResponseRedirects('/diaporamas/'.$slideshow->getPublicId().'/lecture');

        $data = $this->player('/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertSame([$private->getPublicId()], array_column($data['slides'], 'post'), 'Partager vaut autorisation.');
        self::assertSame('/diaporamas?onglet=partages', $data['closeUrl']);
        self::assertSelectorNotExists('a[href="/diaporamas/'.$slideshow->getPublicId().'"]', 'Pas de réglages pour un diaporama partagé.');
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/partage');
        self::assertResponseStatusCodeSame(404);

        $this->login($this->user('hugo'));
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertResponseStatusCodeSame(404, 'Ni partagé avec Hugo.');

        // Partage retiré : plus d'accès, plus de notification, plus de menu.
        $this->login($camille);
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/partage');
        $this->client->submit($crawler->selectButton('Retirer')->form());
        self::assertResponseRedirects();
        $this->login($leo);
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertResponseStatusCodeSame(404);
        $crawler = $this->client->request('GET', '/notifications');
        self::assertCount(0, $crawler->filter('.notif'));
        self::assertCount(0, $crawler->filter('a.nav[href="/diaporamas"]'));
    }

    public function testASlideshowSharedWithAFediverseAccountByPrivateMessage(): void
    {
        $camille = $this->register('camille');
        $photo = $this->publish($camille->getAccount(), 'Plage', visibility: Visibility::Followers);
        $slideshow = $this->saved($camille, [$photo], 'Vacances <en famille>');

        $this->login($camille);
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/partage');
        $this->client->submit($crawler->selectButton('Partager')->form(['slideshow_share[account]' => '@alice@remote.test']));
        self::assertResponseRedirects();

        $share = self::getContainer()->get(SlideshowShareRepository::class)->findOneBy([]);
        self::assertInstanceOf(SlideshowShare::class, $share);
        self::assertSame('alice@remote.test', $share->getRecipient()->getAcct());
        $create = $this->fediverse()->delivered('Create');
        self::assertCount(1, $create, 'Un message privé.');
        $note = $create[0]['object'];
        self::assertIsArray($note);
        self::assertSame([FakeFediverse::ALICE], $note['to'], 'Adressé à Alice seule.');
        self::assertSame([], $note['cc']);
        self::assertSame([['type' => 'Mention', 'href' => FakeFediverse::ALICE, 'name' => '@alice@remote.test']], $note['tag']);
        $link = 'http://localhost/diaporamas/'.$slideshow->getPublicId().'/lecture?cle='.$share->getKey();
        self::assertIsString($note['content']);
        self::assertStringContainsString(htmlspecialchars($link), $note['content']);
        self::assertStringContainsString('« Vacances &lt;en famille&gt; »', $note['content']);

        // Le lien s'ouvre sans se connecter ; sans la clé, ou avec une autre, non.
        $this->client->getCookieJar()->clear();
        $data = $this->player('/diaporamas/'.$slideshow->getPublicId().'/lecture?cle='.$share->getKey());
        self::assertSame([$photo->getPublicId()], array_column($data['slides'], 'post'));
        self::assertSame('/@camille', $data['closeUrl']);
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/lecture?cle='.str_repeat('0', 32));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertResponseRedirects('/connexion');

        // Diaporama supprimé : le message est retiré, le lien ne mène plus nulle part.
        $this->login($camille);
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId());
        $this->client->submit($crawler->selectButton('Supprimer')->form());
        $delete = $this->fediverse()->delivered('Delete');
        self::assertCount(1, $delete);
        $tombstone = $delete[0]['object'];
        self::assertIsArray($tombstone);
        self::assertSame($note['id'], $tombstone['id']);
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/lecture?cle='.$share->getKey());
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param list<Post> $posts
     */
    private function saved(\App\Core\Domain\Account\User $owner, array $posts, string $title): Slideshow
    {
        $this->login($owner);
        $this->submit($posts, ['title' => $title], save: true);
        self::assertResponseRedirects('/diaporamas');

        return $this->slideshow($title);
    }

    private function slideshow(string $title): Slideshow
    {
        $slideshow = self::getContainer()->get(SlideshowRepository::class)->findOneBy(['title' => $title]);
        self::assertInstanceOf(Slideshow::class, $slideshow);

        return $slideshow;
    }

    private function user(string $username): \App\Core\Domain\Account\User
    {
        $user = self::getContainer()->get(\App\Core\Infrastructure\Doctrine\UserRepository::class)->findOneBy(['email' => $username.'@exemple.test']);
        self::assertInstanceOf(\App\Core\Domain\Account\User::class, $user);

        return $user;
    }

    private function publish(Account $account, string $caption, ?string $date = null, Visibility $visibility = Visibility::Public): Post
    {
        $post = self::getContainer()->get(PostComposer::class)->publish($account, $caption, [['file' => $this->jpeg(), 'alt' => null]], $visibility);
        if (null !== $date) {
            $post->redate(new \DateTimeImmutable($date));
            self::getContainer()->get(EntityManagerInterface::class)->flush();
        }

        return $post;
    }

    /**
     * @param list<Post>           $posts
     * @param array<string, mixed> $settings
     */
    private function submit(array $posts, array $settings = [], bool $save = false, string $url = '/diaporamas/nouveau'): Crawler
    {
        $crawler = $this->client->request('GET', $url);
        /** @var array{slideshow: array<string, mixed>} $values */
        $values = $crawler->selectButton($save ? 'Enregistrer le diaporama' : 'Lancer le diaporama')->form()->getPhpValues();
        $values['slideshow']['posts'] = implode(',', array_map(static fn (Post $post): string => $post->getPublicId(), $posts));
        foreach ($settings as $name => $value) {
            $values['slideshow'][$name] = $value;
        }

        return $this->client->request('POST', $url, $values);
    }

    /**
     * @return array{title: string, slides: list<array<string, mixed>>, closeUrl: string}
     */
    private function player(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $player = $crawler->filter('[data-controller="slideshow"]');
        self::assertCount(1, $player);
        /** @var array{title: string, slides: list<array<string, mixed>>, closeUrl: string} $data */
        $data = json_decode((string) $player->attr('data-slideshow-data-value'), true, flags: \JSON_THROW_ON_ERROR);

        return $data;
    }

    private function fediverse(): FakeFediverse
    {
        $fediverse = self::getContainer()->get(FakeFediverse::class);
        self::assertInstanceOf(FakeFediverse::class, $fediverse);

        return $fediverse;
    }
}
