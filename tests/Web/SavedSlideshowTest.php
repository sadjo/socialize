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
use App\Web\Controller\SlideshowController;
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
        self::assertCount(0, $crawler->filter('.ptabs'), 'Un seul onglet aurait du contenu : pas de liste d’onglets.');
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
        // Écran de lancement : miniatures du diaporama en fond (répétées pour couvrir l'écran), trois boutons sur une ligne.
        self::assertCount(120, $this->client->getCrawler()->filter('.ss-start .ss-cover img'));
        self::assertSame(['Lancer', 'Projeter'], $this->client->getCrawler()->filter('.ss-start .ss-actions .ss-action')->each(static fn (Crawler $button): string => trim($button->text())));
        self::assertSelectorExists('.ss-start .ss-actions button use[href="#i-tv"]');
        self::assertSelectorExists(\sprintf('.ss-start > a.ss-edit[href="/diaporamas/%s"]', $slideshow->getPublicId()), 'Modifier les réglages, sous les boutons.');
        self::assertSelectorExists('.ss-start #ss-tips[hidden]');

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
        // Pas de suppression depuis la liste : elle se fait depuis l'écran de modification, avec confirmation.
        $crawler = $this->client->request('GET', '/diaporamas');
        self::assertCount(0, $crawler->filter('.slideshow-list form[action$="/supprimer"]'));
        $crawler = $this->client->request('GET', '/diaporamas/'.$summer->getPublicId());
        $form = $crawler->filter(\sprintf('form[action="/diaporamas/%s/supprimer"]', $summer->getPublicId()));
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
        self::assertCount(0, $crawler->filter('.ptabs'), 'Seulement des diaporamas partagés : pas de liste d’onglets.');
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

    public function testThePostsOfASlideshowAreSeenAsAList(): void
    {
        $camille = $this->register('camille');
        $leo = $this->register('leo');
        $this->register('hugo');
        $beach = $this->publish($camille->getAccount(), 'Plage', date: '2026-06-01 10:00');
        $private = $this->publish($camille->getAccount(), 'Juste pour moi', date: '2026-07-01 10:00', visibility: Visibility::Private);
        $this->publish($camille->getAccount(), 'Pas dans le diaporama');
        $slideshow = $this->saved($camille, [$beach, $private], 'Été');
        $list = '/diaporamas/'.$slideshow->getPublicId().'/publications';

        // Bouton sur la vignette, et sur l'écran de lancement, au-dessus de « Modifier les réglages ».
        $crawler = $this->client->request('GET', '/diaporamas');
        self::assertCount(1, $crawler->filter(\sprintf('.slideshow-list .ss-tile a.ss-tile-btn[href="%s"]', $list)));
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertSame([$list, '/diaporamas/'.$slideshow->getPublicId()], $crawler->filter('.ss-start > a.ss-edit')->each(static fn (Crawler $link): string => (string) $link->attr('href')));

        // Du plus récent au plus ancien, même pour un diaporama du plus ancien au plus récent ; avec j'aime et commentaires.
        $crawler = $this->client->request('GET', $list);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.pf-head h1', 'Été');
        self::assertSelectorTextContains('.pf-head small', '2 publications');
        self::assertSame(['post-'.$private->getPublicId(), 'post-'.$beach->getPublicId()], $crawler->filter('.feed article.post')->each(static fn (Crawler $post): string => (string) $post->attr('id')));
        self::assertCount(2, $crawler->filter('.feed form[action$="/aimer"]'));
        self::assertSelectorExists('a.btn.pri[href="/diaporamas/'.$slideshow->getPublicId().'/lecture"]');
        self::assertSelectorExists('a.btn[href="/diaporamas/'.$slideshow->getPublicId().'"]', 'Modifier les réglages.');

        // Partagé avec Léo : la publication privée se voit, sans j'aime, commentaires ni lien vers sa page.
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/partage');
        $this->client->submit($crawler->selectButton('Partager')->form(['slideshow_share[account]' => '@leo']));
        $this->login($leo);
        $crawler = $this->client->request('GET', '/diaporamas?onglet=partages');
        self::assertCount(1, $crawler->filter(\sprintf('.slideshow-list a.ss-tile-btn[href="%s"]', $list)));
        $crawler = $this->client->request('GET', $list);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.pf-head small', 'diaporama de Camille');
        self::assertSelectorNotExists('a.btn[href="/diaporamas/'.$slideshow->getPublicId().'"]', 'Pas de réglages pour un diaporama partagé.');
        $open = $crawler->filter('#post-'.$beach->getPublicId());
        self::assertCount(1, $open->filter('form[action$="/aimer"]'));
        self::assertCount(1, $open->filter(\sprintf('a.ago[href="/p/%s"]', $beach->getPublicId())));
        $locked = $crawler->filter('#post-'.$private->getPublicId());
        self::assertStringContainsString('Juste pour moi', $locked->text());
        self::assertCount(0, $locked->filter('form'));
        self::assertCount(0, $locked->filter(\sprintf('a[href^="/p/%s"]', $private->getPublicId())));

        $this->login($this->user('hugo'));
        $this->client->request('GET', $list);
        self::assertResponseStatusCodeSame(404, 'Ni partagé avec Hugo.');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $list);
        self::assertResponseRedirects('/connexion');
    }

    public function testTheListOfPostsLoadsTheNextOnesWhileScrolling(): void
    {
        $camille = $this->register('camille');
        $posts = [];
        for ($i = 1; $i <= SlideshowController::LIST_PAGE_SIZE + 1; ++$i) {
            $posts[] = $this->publish($camille->getAccount(), 'Photo '.$i, date: \sprintf('2026-06-%02d 10:00', $i));
        }
        $slideshow = $this->saved($camille, $posts, 'Juin');
        $list = '/diaporamas/'.$slideshow->getPublicId().'/publications';

        $crawler = $this->client->request('GET', $list);
        self::assertCount(SlideshowController::LIST_PAGE_SIZE, $crawler->filter('.feed article.post'));
        $more = $crawler->filter('#feed-more a')->attr('href');
        self::assertSame($list.'?page=2', $more);

        $this->client->request('GET', $more, server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_X_SOCIALIZE_NEXT_PAGE' => '1']);
        self::assertResponseIsSuccessful();
        $stream = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('id="post-'.$posts[0]->getPublicId().'"', $stream, 'La plus ancienne en dernier.');
        self::assertStringContainsString('<turbo-stream action="remove" target="feed-more">', $stream);
    }

    public function testTheListShowsWhoEachSlideshowIsSharedWith(): void
    {
        $camille = $this->register('camille');
        $this->register('leo');
        $this->register('hugo');
        $photo = $this->publish($camille->getAccount(), 'Plage');
        $summer = $this->saved($camille, [$photo], 'Été');
        $this->saved($camille, [$photo], 'Hiver');
        $crawler = $this->client->request('GET', '/diaporamas/'.$summer->getPublicId().'/partage');
        $this->client->submit($crawler->selectButton('Partager')->form(['slideshow_share[account]' => '@leo, @hugo']));
        self::assertResponseRedirects();
        self::assertStringContainsString('Diaporama partagé avec Leo, Hugo.', $this->client->followRedirect()->text());

        $crawler = $this->client->request('GET', '/diaporamas');
        $rows = $crawler->filter('.slideshow-list li');
        $summerRow = $rows->reduce(static fn (Crawler $li): bool => str_contains($li->filter('b')->text(), 'Été'));
        self::assertSame(['Leo', 'Hugo'], $summerRow->filter('.slideshow-recipient .name')->each(static fn (Crawler $who): string => $who->text()));
        self::assertSame('@leo', $summerRow->filter('.slideshow-recipient')->first()->attr('title'));
        // Vignette : couverture (premier média du diaporama) qui le lance, case ronde, boutons d'action.
        self::assertCount(1, $summerRow->filter('img.ss-tile-cover'));
        self::assertSame('/diaporamas/'.$summer->getPublicId().'/lecture', $summerRow->filter('a.ss-tile-link')->attr('href'));
        self::assertCount(1, $summerRow->filter('.ss-tile-check input[type="checkbox"][form="slideshow-bulk"]'));
        self::assertSame(['Lire', 'Voir les publications', 'Modifier', 'Partager'], $summerRow->filter('.slideshow-actions .ss-tile-btn')->each(static fn (Crawler $button): string => (string) $button->attr('title')));
        $winterRow = $rows->reduce(static fn (Crawler $li): bool => str_contains($li->filter('b')->text(), 'Hiver'));
        self::assertCount(0, $winterRow->filter('.slideshow-recipient'));
        self::assertStringContainsString('Pas encore partagé', $winterRow->text());
    }

    public function testSeveralSlideshowsAreSharedWithSeveralAccountsAtOnce(): void
    {
        $camille = $this->register('camille');
        $leo = $this->register('leo');
        $this->register('hugo');
        $photo = $this->publish($camille->getAccount(), 'Plage');
        $summer = $this->saved($camille, [$photo], 'Été');
        $winter = $this->saved($camille, [$photo], 'Hiver');
        $spring = $this->saved($camille, [$photo], 'Printemps');

        $crawler = $this->client->request('GET', '/diaporamas');
        self::assertCount(3, $crawler->filter('.slideshow-list input[type="checkbox"][form="slideshow-bulk"]'), 'Une case par diaporama, reliée au formulaire de partage.');
        self::assertSelectorExists('form#slideshow-bulk input#slideshow_share_account[data-controller="mention"]');
        self::assertSelectorExists('.slideshow-mine > section.slideshow-bulk[hidden][data-slideshow-bulk-target="panel"]', 'Carte cachée tant que rien n’est coché.');

        // Rien de coché, ou un compte inconnu : rien n'est partagé.
        $this->client->submit($crawler->selectButton('Partager la sélection')->form(['slideshow_share[account]' => '@leo']));
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.slideshow-bulk', 'Cochez au moins un diaporama à partager.');
        self::assertSelectorNotExists('.slideshow-bulk[hidden]', 'Envoi refusé : la carte reste visible, avec son erreur.');
        $form = $this->client->getCrawler()->selectButton('Partager la sélection')->form(['slideshow_share[account]' => '@leo @personne']);
        $this->tick($form, [$summer, $winter]);
        $this->client->submit($form);
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.slideshow-bulk .field-errors', 'Le compte @personne n’existe pas sur cette instance.');
        self::assertSame([], self::getContainer()->get(SlideshowShareRepository::class)->findAll());

        $form = $this->client->getCrawler()->selectButton('Partager la sélection')->form(['slideshow_share[account]' => '@leo @hugo']);
        $this->tick($form, [$summer, $winter]);
        $this->client->submit($form);
        self::assertResponseRedirects('/diaporamas');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('2 diaporamas partagés avec Leo, Hugo.', $crawler->text());
        $shares = self::getContainer()->get(SlideshowShareRepository::class);
        foreach ([$summer, $winter] as $slideshow) {
            self::assertSame(['leo', 'hugo'], array_map(static fn (SlideshowShare $share): string => $share->getRecipient()->getAcct(), $shares->of($slideshow)));
        }
        self::assertSame([], $shares->of($spring));

        // Déjà partagé avec Léo : seul le nouveau diaporama lui est ajouté, sans doublon.
        $form = $crawler->selectButton('Partager la sélection')->form(['slideshow_share[account]' => '@leo']);
        $this->tick($form, [$summer, $spring]);
        $this->client->submit($form);
        self::assertResponseRedirects('/diaporamas');
        self::assertCount(5, $shares->findAll());

        $this->login($leo);
        $crawler = $this->client->request('GET', '/diaporamas?onglet=partages');
        self::assertCount(3, $crawler->filter('.slideshow-list li'));
        $this->client->request('POST', '/diaporamas', ['slideshow_share' => ['account' => '@hugo']]);
        self::assertResponseStatusCodeSame(404, 'Léo n’a pas de diaporama à lui.');

        // Léo enregistre aussi les siens : les deux onglets ont du contenu, la liste des onglets apparaît.
        $leo = $this->user('leo');
        $this->saved($leo, [$this->publish($leo->getAccount(), 'Montagne')], 'À moi');
        $crawler = $this->client->request('GET', '/diaporamas');
        self::assertSame(['/diaporamas', '/diaporamas?onglet=partages'], $crawler->filter('.ptabs a')->each(static fn (Crawler $a): ?string => $a->attr('href')));
    }

    public function testASlideshowIsSharedWhenItIsSaved(): void
    {
        $camille = $this->login($this->register('camille'));
        $this->register('leo');
        $this->register('hugo');
        $photo = $this->publish($camille->getAccount(), 'Plage');

        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
        self::assertSelectorExists('.slideshow-save input#slideshow_share[data-controller="mention"][data-mention-instagram-value="false"]');
        // Carte « Visualiser » (lecteur, vidéo pour le téléviseur) à part ; « Enregistrer » en bouton principal.
        self::assertSame(['Lancer le diaporama', 'Vidéo pour le téléviseur (AirPlay, HDMI)'], $crawler->filter('.slideshow-view button')->each(static fn (Crawler $button): string => trim($button->text())));
        self::assertSelectorExists('.slideshow-view button.btn.pri');
        self::assertSelectorTextContains('.slideshow-save h2', 'Enregistrer');
        self::assertSelectorExists('.slideshow-save button#slideshow_save.btn.pri use[href="#i-check"]');

        // Compte inconnu, ou le sien : le diaporama n'est pas enregistré.
        $this->submit([$photo], ['title' => 'Plage', 'share' => '@leo @personne'], save: true);
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.slideshow-save .field-errors', 'Le compte @personne n’existe pas sur cette instance.');
        $this->submit([$photo], ['title' => 'Plage', 'share' => '@camille'], save: true);
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.slideshow-save .field-errors', 'avec vous-même');
        self::assertSame([], self::getContainer()->get(SlideshowRepository::class)->findAll());

        $this->submit([$photo], ['title' => 'Plage', 'share' => '@leo @hugo'], save: true);
        self::assertResponseRedirects('/diaporamas');
        self::assertStringContainsString('Diaporama « Plage » enregistré et partagé avec Leo, Hugo.', $this->client->followRedirect()->text());
        $slideshow = $this->slideshow('Plage');
        self::assertArrayNotHasKey('share', $slideshow->getSettings(), 'Les comptes ne font pas partie des réglages.');
        $shares = self::getContainer()->get(SlideshowShareRepository::class);
        self::assertSame(['leo', 'hugo'], array_map(static fn (SlideshowShare $share): string => $share->getRecipient()->getAcct(), $shares->of($slideshow)));

        // En le modifiant : les comptes déjà là sont rappelés, le champ repart vide.
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId());
        self::assertSame('', (string) $crawler->filter('#slideshow_share')->attr('value'));
        self::assertSame(['Leo', 'Hugo'], $crawler->filter('.slideshow-save .slideshow-recipient .name')->each(static fn (Crawler $who): string => $who->text()));
    }

    public function testThePostGridBrowsesTheMediaAndShowsTheAudience(): void
    {
        $camille = $this->login($this->register('camille'));
        $album = self::getContainer()->get(PostComposer::class)->publish($camille->getAccount(), 'Album', [['file' => $this->jpeg(), 'alt' => null], ['file' => $this->jpeg(), 'alt' => null], ['file' => $this->jpeg(), 'alt' => null]], Visibility::Followers);
        $single = $this->publish($camille->getAccount(), 'Seule', visibility: Visibility::Public);

        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
        $tile = $crawler->filter(\sprintf('.slideshow-pick:has(input[value="%s"])', $album->getPublicId()));
        self::assertSame('carousel', $tile->attr('data-controller'));
        self::assertSame('pick-'.$album->getPublicId(), $tile->attr('for'), 'Un toucher sur la vignette coche sa case, pas la flèche « Média précédent ».');
        self::assertCount(1, $tile->filter('input[type="checkbox"]#pick-'.$album->getPublicId()));
        self::assertCount(3, $tile->filter('.track .slide img'));
        self::assertSame('1/3', $tile->filter('.cnt')->text());
        self::assertCount(1, $tile->filter('button.nb.next[data-action="carousel#next"]'));
        self::assertSame('Abonnés', $tile->filter('.slideshow-meta .slideshow-vis')->text());

        $tile = $crawler->filter(\sprintf('.slideshow-pick:has(input[value="%s"])', $single->getPublicId()));
        self::assertNull($tile->attr('data-controller'), 'Une seule photo : rien à parcourir.');
        self::assertCount(0, $tile->filter('.nb'));
        self::assertSame('Public', $tile->filter('.slideshow-vis')->text());
    }

    public function testThePostGridLoadsThePostsOfThePeriod(): void
    {
        $camille = $this->login($this->register('camille'));
        $old = $this->publish($camille->getAccount(), 'Ancienne', date: '2021-03-10 12:00');
        $edge = $this->publish($camille->getAccount(), 'Dernier jour', date: '2021-12-31 23:30');
        $recent = $this->publish($camille->getAccount(), 'Récente', date: '2026-06-01 10:00');
        $ids = static fn (Crawler $crawler): array => $crawler->filter('.slideshow-pick input[type="checkbox"]')->each(static fn (Crawler $box): ?string => $box->attr('value'));

        // Grille rechargée par slideshow-setup quand la période change : seulement les publications de la période.
        $crawler = $this->client->request('GET', '/diaporamas/publications?du=2021-01-01&au=2021-12-31');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#slideshow-posts'));
        self::assertSame('2021-01-01', $crawler->filter('[data-slideshow-setup-target="grid"]')->attr('data-from'));
        self::assertSame([$edge->getPublicId(), $old->getPublicId()], $ids($crawler));
        self::assertCount(0, $crawler->filter('.slideshow-pick input:not([checked])'), 'Toutes cochées : slideshow-setup reporte les décochées.');
        $crawler = $this->client->request('GET', '/diaporamas/publications?du=pas-une-date');
        self::assertSame([$recent->getPublicId(), $edge->getPublicId(), $old->getPublicId()], $ids($crawler), 'Sans période valide : toutes.');

        // Diaporama enregistré sur 2021 : sa grille ne charge que 2021, et le lecteur retrouve ses publications.
        $this->submit([$old, $edge], ['title' => '2021', 'from' => '2021-01-01', 'to' => '2021-12-31'], save: true);
        $slideshow = $this->slideshow('2021');
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId());
        self::assertSame([$edge->getPublicId(), $old->getPublicId()], $ids($crawler));
        self::assertSame('/diaporamas/publications', $crawler->filter('[data-controller="slideshow-setup"]')->attr('data-slideshow-setup-posts-url-value'));
        $data = $this->player('/diaporamas/'.$slideshow->getPublicId().'/lecture');
        self::assertSame([$old->getPublicId(), $edge->getPublicId()], array_column($data['slides'], 'post'));

        $this->login($this->register('leo'));
        $crawler = $this->client->request('GET', '/diaporamas/publications');
        self::assertSame([], $ids($crawler), 'Seulement ses propres publications.');
    }

    public function testTwoSlideshowsCannotHaveTheSameTitle(): void
    {
        $camille = $this->login($this->register('camille'));
        $photo = $this->publish($camille->getAccount(), 'Plage');
        $this->saved($camille, [$photo], 'Été 2023');
        $other = $this->saved($camille, [$photo], 'Hiver');

        // Même titre (espaces compris) : refusé, signalé sous le titre ; un seul diaporama.
        $this->submit([$photo], ['title' => ' Été   2023 '], save: true);
        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('.slideshow-save .field-errors', 'Vous avez déjà un diaporama « Été 2023 »');
        self::assertCount(2, self::getContainer()->get(SlideshowRepository::class)->findAll());

        // Un autre diaporama ne peut pas prendre ce titre ; le sien se garde en le modifiant.
        $this->submit([$photo], ['title' => 'Été 2023'], save: true, url: '/diaporamas/'.$other->getPublicId());
        self::assertResponseIsUnprocessable();
        $summer = $this->slideshow('Été 2023');
        $this->submit([$photo], ['title' => 'Été 2023', 'photoDuration' => '9'], save: true, url: '/diaporamas/'.$summer->getPublicId());
        self::assertResponseRedirects('/diaporamas');
    }

    public function testOnlyThePostsOfThePeriodAreKeptAndOldSlideshowsAreTidied(): void
    {
        $camille = $this->login($this->register('camille'));
        $old = $this->publish($camille->getAccount(), 'Ancienne', date: '2021-03-10 12:00');
        $inYear = $this->publish($camille->getAccount(), '2021', date: '2021-08-01 12:00');
        $recent = $this->publish($camille->getAccount(), 'Récente', date: '2026-06-01 10:00');

        // Enregistré avec une publication cochée hors de la période : elle n'est pas gardée.
        $this->submit([$recent, $inYear, $old], ['title' => '2021', 'from' => '2021-01-01', 'to' => '2021-12-31'], save: true);
        $saved = $this->slideshow('2021');
        self::assertSame($inYear->getPublicId().','.$old->getPublicId(), $saved->getSettings()['posts']);
        self::assertTrue($saved->hasPostsInPeriod());

        // Diaporama enregistré avant la v0.9.87 : remis en ordre à l'affichage de la liste, sans changer de date.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $before = self::getContainer()->get(\App\Core\Application\Slideshow\Slideshows::class)->create($this->user('camille')->getAccount(), 'Ancien 2021', ['posts' => implode(',', [$recent->getPublicId(), $inYear->getPublicId(), $old->getPublicId()]), 'from' => '2021-01-01', 'to' => '2021-12-31']);
        $updatedAt = $before->getUpdatedAt();
        $crawler = $this->client->request('GET', '/diaporamas');
        $em->clear();
        $tidied = $this->slideshow('Ancien 2021');
        self::assertSame($inYear->getPublicId().','.$old->getPublicId(), $tidied->getSettings()['posts']);
        self::assertTrue($tidied->hasPostsInPeriod());
        self::assertSame($updatedAt->format('Y-m-d H:i:s'), $tidied->getUpdatedAt()->format('Y-m-d H:i:s'), 'Date de modification inchangée.');
        $tile = $crawler->filter('.slideshow-list li')->reduce(static fn (Crawler $li): bool => 'Ancien 2021' === $li->filter('b')->text());
        self::assertStringContainsString('2 publications', $tile->text(), 'Nombre de publications de la période.');
        $media = $inYear->getMedia()->first();
        self::assertNotFalse($media);
        $thumb = self::getContainer()->get(\App\Media\Application\MediaUrls::class)->derivative($media, \App\Core\Domain\Media\MediaAttachment::DERIVATIVE_THUMB);
        self::assertSame($thumb, $tile->filter('img.ss-tile-cover')->attr('src'), 'Couverture : la première publication de la période.');
    }

    public function testTheCoverIsChosenAmongTheSelectedPosts(): void
    {
        $camille = $this->login($this->register('camille'));
        $first = $this->publish($camille->getAccount(), 'Première', date: '2026-06-02 10:00');
        $album = self::getContainer()->get(PostComposer::class)->publish($camille->getAccount(), 'Album', [['file' => $this->jpeg(), 'alt' => null], ['file' => $this->jpeg(), 'alt' => null]]);
        $album->redate(new \DateTimeImmutable('2026-06-01 10:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $second = $album->getMedia()->get(1);
        self::assertNotNull($second);

        // Grille : chaque média porte son identifiant, chaque publication un bouton « Couverture ».
        $crawler = $this->client->request('GET', '/diaporamas/nouveau');
        $tile = $crawler->filter(\sprintf('.slideshow-pick:has(input[value="%s"])', $album->getPublicId()));
        self::assertSame([$album->getMedia()->get(0)?->getPublicId(), $second->getPublicId()], $tile->filter('.slide')->each(static fn (Crawler $slide): ?string => $slide->attr('data-media')));
        self::assertCount(1, $tile->filter('button.slideshow-cover-btn[data-action="slideshow-setup#chooseCover"]'));

        // Deuxième photo de l'album choisie : gardée avec les réglages, couverture de la vignette.
        $this->submit([$first, $album], ['title' => 'Juin', 'cover' => $second->getPublicId()], save: true);
        self::assertResponseRedirects('/diaporamas');
        $slideshow = $this->slideshow('Juin');
        self::assertSame($second->getPublicId(), $slideshow->getSettings()['cover']);
        $urls = self::getContainer()->get(\App\Media\Application\MediaUrls::class);
        $crawler = $this->client->request('GET', '/diaporamas');
        self::assertSame($urls->derivative($second, \App\Core\Domain\Media\MediaAttachment::DERIVATIVE_THUMB), $crawler->filter('.slideshow-list img.ss-tile-cover')->attr('src'));
        $crawler = $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId());
        self::assertSame($second->getPublicId(), $crawler->filter('#slideshow_cover')->attr('value'), 'Retrouvée en modifiant le diaporama.');

        // Publication de la couverture décochée : retour à la première publication retenue.
        $this->submit([$first], ['title' => 'Juin', 'cover' => $second->getPublicId()], save: true, url: '/diaporamas/'.$slideshow->getPublicId());
        $crawler = $this->client->request('GET', '/diaporamas');
        $media = $first->getMedia()->first();
        self::assertNotFalse($media);
        self::assertSame($urls->derivative($media, \App\Core\Domain\Media\MediaAttachment::DERIVATIVE_THUMB), $crawler->filter('.slideshow-list img.ss-tile-cover')->attr('src'));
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
        // Publications en liste, avec la même clé.
        $listUrl = '/diaporamas/'.$slideshow->getPublicId().'/publications?cle='.$share->getKey();
        self::assertSelectorExists(\sprintf('.ss-start > a.ss-list[href="%s"]', $listUrl));
        $crawler = $this->client->request('GET', $listUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#post-'.$photo->getPublicId()));
        self::assertSelectorExists(\sprintf('a.btn.pri[href="/diaporamas/%s/lecture?cle=%s"]', $slideshow->getPublicId(), $share->getKey()));
        $this->client->request('GET', '/diaporamas/'.$slideshow->getPublicId().'/publications?cle='.str_repeat('0', 32));
        self::assertResponseStatusCodeSame(404);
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

    /**
     * Coche des diaporamas dans le formulaire « Partager la sélection ».
     *
     * @param list<Slideshow> $slideshows
     */
    private function tick(\Symfony\Component\DomCrawler\Form $form, array $slideshows): void
    {
        $ids = array_map(static fn (Slideshow $slideshow): string => $slideshow->getPublicId(), $slideshows);
        foreach ($form->all() as $field) {
            if ($field instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField && str_starts_with($field->getName(), 'slideshow_share[slideshows]') && \in_array($field->availableOptionValues()[0] ?? null, $ids, true)) {
                $field->tick();
            }
        }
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
