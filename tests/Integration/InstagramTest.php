<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Domain\Account\User;
use App\Core\Domain\Post\CrosspostTarget;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\Visibility;
use App\Core\Domain\Story\StoryLayers;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Crosspost\Meta\Application\InstagramConnections;
use App\Crosspost\Meta\Application\InstagramException;
use App\Crosspost\Meta\Application\InstagramPublishing;
use App\Crosspost\Meta\Application\RefreshInstagramTokens;
use App\Crosspost\Meta\Application\RefreshInstagramTokensHandler;
use App\Crosspost\Meta\Domain\CrosspostStatus;
use App\Crosspost\Meta\Domain\InstagramAppSettings;
use App\Crosspost\Meta\Domain\InstagramConnection;
use App\Crosspost\Meta\Domain\InstagramCrosspost;
use App\Crosspost\Meta\Infrastructure\Doctrine\InstagramAppSettingsRepository;
use App\Crosspost\Meta\Infrastructure\Doctrine\InstagramConnectionRepository;
use App\Crosspost\Meta\Infrastructure\Doctrine\InstagramCrosspostRepository;
use App\Crosspost\Meta\Infrastructure\InstagramVault;
use App\Media\Application\PostComposer;
use App\Media\Application\ProcessVideo;
use App\Media\Application\ProcessVideoHandler;
use App\Media\Application\StoryComposer;
use App\Tests\AppWebTestCase;
use App\Tests\Support\TestStorage;
use Symfony\Component\HttpFoundation\File\File;

final class InstagramTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeInstagram::reset();
    }

    public function testConnectingThroughInstagramStoresAnEncryptedToken(): void
    {
        $this->login($this->register('camille'));
        $crawler = $this->client->request('GET', '/settings/instagram');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.ptabs a[href="/settings/instagram"].on');
        self::assertSelectorTextContains('main code', 'http://localhost/reglages/instagram/retour');

        // Vers Instagram : application de l'instance, adresse de retour, droits de publication, état aléatoire.
        $this->client->submit($crawler->selectButton('Se connecter à Instagram')->form());
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://www.instagram.com/oauth/authorize?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame('1234567890', $query['client_id'] ?? null);
        self::assertSame('http://localhost/reglages/instagram/retour', $query['redirect_uri'] ?? null);
        self::assertSame('instagram_business_basic,instagram_business_content_publish', $query['scope'] ?? null);
        $state = $query['state'] ?? null;
        self::assertIsString($state);

        // Retour avec un autre état : refusé.
        $this->client->request('GET', '/reglages/instagram/retour', ['code' => FakeInstagram::CODE, 'state' => 'autre']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.error', 'recommencez');
        self::assertNull($this->connection());

        // Bon état (l'état n'est valable qu'une fois : on repasse par Instagram).
        $crawler = $this->client->request('GET', '/settings/instagram');
        $this->client->submit($crawler->selectButton('Se connecter à Instagram')->form());
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->client->request('GET', '/reglages/instagram/retour', ['code' => FakeInstagram::CODE.'#_', 'state' => $query['state'] ?? '']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Instagram connecté (@camille.photo).');
        self::assertSelectorTextContains('.zip', 'Connecté');

        $connection = $this->connection();
        self::assertInstanceOf(InstagramConnection::class, $connection);
        self::assertSame(FakeInstagram::USER_ID, $connection->getInstagramUserId());
        self::assertStringNotContainsString('jeton-long-1', $connection->getTokenEncrypted());
        self::assertSame('jeton-long-1', self::getContainer()->get(InstagramVault::class)->decrypt($connection->getTokenEncrypted()));
        self::assertGreaterThan(new \DateTimeImmutable('+59 days'), $connection->getTokenExpiresAt());

        // Règles : abonnés aussi, et stories. Chaque case précède son étiquette (pastille surlignée une fois cochée).
        $crawler = $this->client->request('GET', '/settings/instagram');
        $public = $crawler->filter('.choices input[value="public"]');
        self::assertSame('checked', $public->attr('checked'), 'Public coché par défaut.');
        self::assertSame($public->attr('id'), $crawler->filter('.choices input[value="public"] + label')->attr('for'));
        $form = $crawler->selectButton('Enregistrer les règles')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['instagram_rules'] ?? null);
        $values['instagram_rules']['visibilities'] = ['public', 'followers'];
        $values['instagram_rules']['stories'] = '1';
        $this->client->request('POST', '/settings/instagram', $values);
        self::assertResponseRedirects('/settings/instagram');
        $connection = $this->connection();
        self::assertInstanceOf(InstagramConnection::class, $connection);
        self::assertTrue($connection->checksByDefault(Visibility::Followers));
        self::assertTrue($connection->checksByDefault(Visibility::Public, story: true));
        self::assertFalse($connection->checksByDefault(Visibility::Private));

        $this->client->followRedirect();
        $this->client->submit($this->client->getCrawler()->selectButton('Déconnecter')->form());
        self::assertNull($this->connection());
    }

    public function testEachAccountCanUseItsOwnMetaApp(): void
    {
        $this->login($this->register('camille'));
        $crawler = $this->client->request('GET', '/settings/instagram');
        self::assertSelectorTextContains('#application-meta', 'celle de l’instance est utilisée');

        // Sans clé secrète, une première application est refusée.
        $form = $crawler->selectButton('Enregistrer l’application')->form();
        $form['instagram_app[appId]'] = '555000111';
        $this->client->submit($form);
        self::assertSelectorTextContains('#application-meta', 'Indiquez la clé secrète');
        self::assertNull($this->ownApp());

        $form['instagram_app[secret]'] = 'secret-a-moi';
        $this->client->submit($form);
        self::assertResponseRedirects('/settings/instagram');
        $own = $this->ownApp();
        self::assertInstanceOf(InstagramAppSettings::class, $own);
        self::assertSame('555000111', $own->getAppId());
        self::assertStringNotContainsString('secret-a-moi', $own->getSecretEncrypted(), 'Clé secrète chiffrée.');
        $crawler = $this->client->followRedirect();
        self::assertSame('', $crawler->filter('input[name="instagram_app[secret]"]')->attr('value') ?? '', 'Jamais réaffichée.');
        self::assertSelectorTextContains('#application-meta', '555000111');

        // Connexion avec son application : son identifiant vers Instagram, sa clé secrète à l'échange du code.
        $this->client->submit($crawler->selectButton('Se connecter à Instagram')->form());
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertSame('555000111', $query['client_id'] ?? null);
        FakeInstagram::$secret = 'secret-a-moi';
        $this->client->request('GET', '/reglages/instagram/retour', ['code' => FakeInstagram::CODE, 'state' => $query['state'] ?? '']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Instagram connecté');
        $exchange = array_values(array_filter(FakeInstagram::$requests, static fn (array $r): bool => '/oauth/access_token' === $r['path']));
        self::assertSame('secret-a-moi', $exchange[0]['params']['client_secret'] ?? null);

        // Nouvel identifiant, clé laissée vide : la clé enregistrée est gardée.
        $form = $this->client->getCrawler()->selectButton('Enregistrer l’application')->form();
        $form['instagram_app[appId]'] = '555000222';
        $this->client->submit($form);
        $own = $this->ownApp();
        self::assertInstanceOf(InstagramAppSettings::class, $own);
        self::assertSame('555000222', $own->getAppId());
        self::assertSame('secret-a-moi', self::getContainer()->get(InstagramVault::class)->decrypt($own->getSecretEncrypted()));

        // Application retirée : la connexion reste, une nouvelle connexion passe par l'application de l'instance.
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Retirer mon application')->form());
        self::assertNull($this->ownApp());
        self::assertInstanceOf(InstagramConnection::class, $this->connection());
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Reconnecter Instagram')->form());
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertSame('1234567890', $query['client_id'] ?? null);
    }

    /**
     * Applications Meta récentes : « connexion unifiée » (Facebook Login for Business avec une configuration), API
     * jointe sur graph.facebook.com.
     */
    public function testAMetaAppSecretSavedWithAnotherAppSecretAsksToBeEnteredAgain(): void
    {
        $camille = $this->login($this->register('camille'));
        // Clé chiffrée avec un autre APP_SECRET (secret changé, ou base copiée depuis une autre instance).
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->persist(new InstagramAppSettings($camille->getAccount(), '555000111', new InstagramVault('autre-secret')->encrypt('secret-ancien'), new \DateTimeImmutable()));
        $em->flush();

        $crawler = $this->client->request('GET', '/settings/instagram');
        self::assertResponseIsSuccessful('La page s’affiche au lieu d’une erreur 500.');
        self::assertSelectorTextContains('#application-meta', 'ne peut plus être lue');

        // Connexion : l'application de l'instance prend le relais tant que la clé n'est pas ressaisie.
        $this->client->submit($crawler->selectButton('Se connecter à Instagram')->form());
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertSame('1234567890', $query['client_id'] ?? null);

        // Enregistrer sans la clé est refusé ; avec, elle redevient lisible.
        $form = $this->client->request('GET', '/settings/instagram')->selectButton('Enregistrer l’application')->form();
        $this->client->submit($form);
        self::assertSelectorTextContains('#application-meta', 'indiquez-la de nouveau');
        $form['instagram_app[secret]'] = 'secret-nouveau';
        $this->client->submit($form);
        self::assertResponseRedirects('/settings/instagram');
        $own = $this->ownApp();
        self::assertInstanceOf(InstagramAppSettings::class, $own);
        self::assertSame('secret-nouveau', self::getContainer()->get(InstagramVault::class)->decrypt($own->getSecretEncrypted()));
        $this->client->followRedirect();
        self::assertSelectorTextNotContains('#application-meta', 'ne peut plus être lue');
    }

    public function testTheUnifiedLoginOfRecentMetaApps(): void
    {
        $camille = $this->register('camille');
        $this->login($camille);
        $crawler = $this->client->request('GET', '/settings/instagram');
        $form = $crawler->selectButton('Enregistrer l’application')->form();
        $form['instagram_app[appId]'] = '987650000111';
        $form['instagram_app[secret]'] = 'secret-meta';
        $form['instagram_app[configId]'] = '24680000222';
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#application-meta', 'connexion unifiée, configuration 24680000222');

        // Vers la boîte de dialogue de Facebook Login for Business, avec la configuration et sans « scope ».
        $this->client->submit($crawler->selectButton('Se connecter à Instagram')->form());
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://www.facebook.com/v27.0/dialog/oauth?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame('987650000111', $query['client_id'] ?? null);
        self::assertSame('24680000222', $query['config_id'] ?? null);
        self::assertSame('code', $query['response_type'] ?? null);
        self::assertArrayNotHasKey('scope', $query);

        FakeInstagram::$secret = 'secret-meta';
        $this->client->request('GET', '/reglages/instagram/retour', ['code' => FakeInstagram::CODE, 'state' => $query['state'] ?? '']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Instagram connecté (@camille.photo).');
        $connection = $this->connection();
        self::assertInstanceOf(InstagramConnection::class, $connection);
        self::assertTrue($connection->isUnifiedLogin());
        self::assertSame(FakeInstagram::USER_ID, $connection->getInstagramUserId());
        self::assertSame(FakeInstagram::SYSTEM_TOKEN, $this->token());
        self::assertGreaterThan(new \DateTimeImmutable('+5 years'), $connection->getTokenExpiresAt(), 'Jeton sans expiration.');

        // Publication : mêmes conteneurs, sur graph.facebook.com.
        $post = $this->publish($camille, 'Matin calme');
        self::assertCount(1, FakeInstagram::publishedContainers());
        self::assertSame(CrosspostStatus::Published, $this->crosspostOf($post)->getStatus());
        $hosts = array_unique(array_map(static fn (array $r): string => $r['host'], array_filter(FakeInstagram::$requests, static fn (array $r): bool => str_ends_with($r['path'], '/media_publish'))));
        self::assertSame(['graph.facebook.com'], array_values($hosts));
    }

    /**
     * Connexion unifiée avec le droit instagram_manage_contents : republier remplace la publication Instagram, et
     * supprimer la publication ici la supprime sur Instagram.
     */
    public function testRepublishingAndDeletingFollowOnInstagram(): void
    {
        $camille = $this->unifiedConnected('camille');
        self::assertTrue($this->connection()?->canDelete());
        FakeInstagram::$permalinkMisses = 1;
        $post = $this->publish($camille, 'Lac');
        $crosspost = $this->crosspostOf($post);
        self::assertSame('media-1', $crosspost->getInstagramMediaId());
        self::assertSame('https://www.instagram.com/p/media-1/', $crosspost->getPermalink(), 'Lien redemandé quand Instagram ne l’a pas donné tout de suite.');

        // Republier : l'ancienne publication est supprimée, la nouvelle la remplace (et son lien est gardé).
        $this->login($camille);
        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertSelectorTextContains('.crosspost-status', 'supprimée aussi sur Instagram si vous la supprimez ici');
        $this->client->submit($crawler->selectButton('Republier')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'La publication Instagram précédente a été supprimée.');
        self::assertSame(['media-1'], FakeInstagram::$deleted);
        $crosspost = $this->crosspostOf($post);
        self::assertSame(CrosspostStatus::Published, $crosspost->getStatus());
        self::assertSame('media-2', $crosspost->getInstagramMediaId());
        self::assertSame('https://www.instagram.com/p/media-2/', $crosspost->getPermalink());

        // Supprimer ici : supprimée sur Instagram.
        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        $this->client->submit($crawler->filter('form[action="/p/'.$post->getPublicId().'/delete"]')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Elle est supprimée aussi sur Instagram.');
        self::assertSame(['media-1', 'media-2'], FakeInstagram::$deleted);
    }

    public function testWithoutTheRightTheInstagramCopyStays(): void
    {
        FakeInstagram::$scopes = ['instagram_basic', 'instagram_content_publish'];
        $camille = $this->unifiedConnected('camille');
        self::assertFalse($this->connection()?->canDelete());
        $post = $this->publish($camille, 'Lac');

        $this->login($camille);
        $this->client->request('GET', '/settings/instagram');
        self::assertSelectorTextContains('.zip', 'ajoutez le droit instagram_manage_contents');
        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        $this->client->submit($crawler->filter('form[action="/p/'.$post->getPublicId().'/delete"]')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Sa copie sur Instagram reste');
        self::assertSame([], FakeInstagram::$deleted);
    }

    public function testAStuckSendingCanBeRelaunched(): void
    {
        $camille = $this->connected('camille');
        $post = $this->publish($camille, 'Lac');
        $crosspost = $this->crosspostOf($post);
        // Envoi resté « en cours » depuis vingt minutes (message perdu).
        $updated = self::getContainer()->get(\Doctrine\DBAL\Connection::class)->update('instagram_crossposts', [
            'status' => CrosspostStatus::Processing->value,
            'updated_at' => new \DateTimeImmutable('-20 minutes')->format('Y-m-d H:i:s'),
        ], ['id' => $crosspost->getId()->toBinary()]);
        self::assertSame(1, $updated);
        self::getContainer()->get('doctrine')->getManager()->clear();

        $this->login($camille);
        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertSelectorTextContains('.crosspost-status', 'bloqué');
        $this->client->submit($crawler->selectButton('Relancer l’envoi')->form());
        self::assertSame(CrosspostStatus::Published, $this->crosspostOf($post)->getStatus());
        self::assertCount(2, FakeInstagram::$published);
    }

    public function testThePublishBoxFollowsTheRulesAndOnlyAppearsWhenConnected(): void
    {
        $this->login($this->register('hugo'));
        $this->client->request('GET', '/compose');
        self::assertSelectorNotExists('[data-controller="crosspost"]', 'Sans Instagram connecté, pas de case.');
        self::assertSelectorExists('.crosspost-hint a[href="/settings/instagram"]', 'Lien vers la connexion d’Instagram.');

        $this->login($this->connected('camille'));
        $this->client->request('GET', '/compose');
        self::assertSelectorExists('[data-controller="crosspost"][data-crosspost-field-value="compose_post[visibility]"]');
        self::assertSame('["public"]', $this->client->getCrawler()->filter('[data-controller="crosspost"]')->attr('data-crosspost-defaults-value'));
        self::assertSelectorExists('input[name="compose_post[crosspostInstagram]"][checked]', 'Publique par défaut : cochée.');
        self::assertSelectorTextContains('[data-controller="crosspost"]', 'Publier aussi sur Instagram (@camille.photo)');

        // Stories : règles non appliquées par défaut.
        $this->client->request('GET', '/stories/new');
        self::assertSelectorExists('input[name="compose_story[crosspostInstagram]"]:not([checked])');
        self::assertSame('[]', $this->client->getCrawler()->filter('[data-controller="crosspost"]')->attr('data-crosspost-defaults-value'));
    }

    public function testAPostAlreadyOnlineCanBeSentAfterwards(): void
    {
        $camille = $this->register('camille');
        // Publiée avant la connexion d'Instagram, sans crosspost.
        $post = self::getContainer()->get(PostComposer::class)->publish($camille->getAccount(), 'Souvenir de l’été', [['file' => $this->jpeg(), 'alt' => null]], Visibility::Followers);
        $this->login($camille);
        $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertSelectorNotExists('form[action$="/instagram"]', 'Instagram non connecté : pas de bouton.');

        self::getContainer()->get(InstagramConnections::class)->connect($this->reloadUser($camille)->getAccount(), FakeInstagram::CODE, 'http://localhost/reglages/instagram/retour');
        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        $form = $crawler->filter('.crosspost-status form[action="/p/'.$post->getPublicId().'/instagram"]');
        self::assertCount(1, $form);
        self::assertStringContainsString('visible de tous', (string) $form->attr('data-turbo-confirm'), 'Publication réservée aux abonnés : avertissement.');
        $this->client->submit($crawler->selectButton('Publier sur Instagram')->form());
        self::assertResponseRedirects('/p/'.$post->getPublicId());

        self::assertCount(1, FakeInstagram::publishedContainers());
        self::assertSame('Souvenir de l’été', FakeInstagram::publishedContainers()[0]['params']['caption'] ?? null);
        $crosspost = $this->crosspostOf($post);
        self::assertSame(CrosspostStatus::Published, $crosspost->getStatus());
        self::assertTrue($this->reload($post)->wantsCrosspost(CrosspostTarget::Instagram));

        // Déjà envoyée : plus de bouton, le lien vers Instagram ; un second envoi ne republie pas.
        $this->client->followRedirect();
        self::assertSelectorNotExists('form[action$="/instagram"]');
        self::assertSelectorTextContains('.crosspost-status', 'Publiée sur Instagram');
        $this->client->request('POST', '/p/'.$post->getPublicId().'/instagram', ['_token' => 'invalide']);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(1, FakeInstagram::$published, 'Rien de republié.');

        // Une publication d'un autre compte : introuvable.
        $other = self::getContainer()->get(PostComposer::class)->publish($this->register('hugo')->getAccount(), 'Mer', [['file' => $this->jpeg(), 'alt' => null]]);
        $this->client->request('POST', '/p/'.$other->getPublicId().'/instagram', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Menu ⋯ d'une publication jamais envoyée : « Publier sur Instagram » (envoi automatique) à côté du partage
     * manuel ; retour sur la page affichée, ici le fil.
     */
    public function testThePostMenuSendsAPostAlreadyOnlineToInstagram(): void
    {
        $camille = $this->register('camille');
        $post = self::getContainer()->get(PostComposer::class)->publish($camille->getAccount(), 'Port au matin', [['file' => $this->jpeg(), 'alt' => null]]);
        $this->login($camille);
        $menu = '#post-'.$post->getPublicId().' .pmenu';

        // Instagram non connecté : le partage manuel seulement.
        $this->client->request('GET', '/local');
        self::assertSelectorNotExists($menu.' form[action$="/instagram"]');
        self::assertSelectorTextContains($menu, 'Partager vers Instagram');
        self::assertSelectorTextNotContains($menu, 'manuellement');

        self::getContainer()->get(InstagramConnections::class)->connect($this->reloadUser($camille)->getAccount(), FakeInstagram::CODE, 'http://localhost/reglages/instagram/retour');
        $crawler = $this->client->request('GET', '/local');
        self::assertCount(1, $crawler->filter($menu.' form[action="/p/'.$post->getPublicId().'/instagram"] button[role="menuitem"]'));
        self::assertSelectorTextContains($menu, 'Partager manuellement vers Instagram');

        $form = $crawler->filter($menu)->selectButton('Publier sur Instagram')->form();
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), [], ['HTTP_REFERER' => 'http://localhost/local']);
        self::assertResponseRedirects('/local');
        self::assertCount(1, FakeInstagram::publishedContainers());
        self::assertSame(CrosspostStatus::Published, $this->crosspostOf($post)->getStatus());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Envoi vers Instagram en cours.');
        self::assertSelectorNotExists($menu.' form[action$="/instagram"]', 'Déjà envoyée : plus d’entrée.');
        self::assertSelectorTextNotContains($menu, 'manuellement');
    }

    /**
     * Retour après l'envoi : la page affichée seulement si elle est sur cette instance.
     */
    public function testSendingAfterwardsNeverRedirectsElsewhere(): void
    {
        $camille = $this->connected('camille');
        $this->login($camille);
        foreach (['https://exemple.org/local', 'http://localhost//exemple.org/x'] as $i => $referer) {
            $post = self::getContainer()->get(PostComposer::class)->publish($this->reloadUser($camille)->getAccount(), 'Essai '.$i, [['file' => $this->jpeg(), 'alt' => null]]);
            $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
            $form = $crawler->selectButton('Publier sur Instagram')->form();
            $this->client->request('POST', $form->getUri(), $form->getPhpValues(), [], ['HTTP_REFERER' => $referer]);
            self::assertResponseRedirects('/p/'.$post->getPublicId());
        }
    }

    /**
     * Instagram n'accepte que des photos et des vidéos : rien n'est proposé pour une publication texte.
     */
    public function testATextPostIsNotSentToInstagram(): void
    {
        $camille = $this->connected('camille');
        $post = self::getContainer()->get(PostComposer::class)->publish($this->reloadUser($camille)->getAccount(), 'Juste un mot', []);
        $this->login($camille);

        $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertSelectorNotExists('form[action$="/instagram"]');
        self::assertSelectorTextNotContains('.pmenu', 'Instagram');
        $this->client->request('GET', '/p/'.$post->getPublicId().'/edit');
        self::assertSelectorNotExists('input[name="edit_post[crosspostInstagram]"]');

        try {
            self::getContainer()->get(InstagramPublishing::class)->sendExisting($this->reload($post));
            self::fail('Une publication texte ne part pas sur Instagram.');
        } catch (InstagramException $e) {
            self::assertStringContainsString('publication texte', $e->getMessage());
        }
        self::assertSame([], FakeInstagram::$containers);
    }

    /**
     * Page Modifier d'une publication jamais envoyée : case « Publier aussi sur Instagram », décochée d'avance.
     */
    public function testEditingAPostCanSendItToInstagram(): void
    {
        $camille = $this->connected('camille');
        $post = self::getContainer()->get(PostComposer::class)->publish($this->reloadUser($camille)->getAccount(), 'Avant', [['file' => $this->jpeg(), 'alt' => null]]);
        $this->login($camille);

        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId().'/edit');
        self::assertSelectorExists('input[name="edit_post[crosspostInstagram]"]:not([checked])');
        $form = $crawler->selectButton('Enregistrer les modifications')->form();
        $form['edit_post[caption]'] = 'Après';
        $box = $form['edit_post[crosspostInstagram]'];
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $box);
        $box->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/p/'.$post->getPublicId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Publication modifiée. Envoi vers Instagram en cours.');
        self::assertCount(1, FakeInstagram::publishedContainers());
        self::assertSame('Après', FakeInstagram::publishedContainers()[0]['params']['caption'] ?? null);

        // Déjà envoyée : plus de case (« Republier » est sur sa page).
        $this->client->request('GET', '/p/'.$post->getPublicId().'/edit');
        self::assertSelectorNotExists('input[name="edit_post[crosspostInstagram]"]');
        self::assertSelectorExists('.compose-extras .music-picker');
    }

    /**
     * Vidéo ajoutée en modifiant, case cochée : l'envoi attend que la vidéo soit convertie, puis part avec elle.
     */
    public function testEditingWithANewVideoSendsToInstagramOnceTheVideoIsReady(): void
    {
        $camille = $this->connected('camille');
        $post = self::getContainer()->get(PostComposer::class)->publish($this->reloadUser($camille)->getAccount(), 'Balade', [['file' => $this->jpeg(1200, 900), 'alt' => null]]);
        $this->login($camille);

        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId().'/edit');
        /** @var array{edit_post: array<string, mixed>} $values */
        $values = $crawler->selectButton('Enregistrer les modifications')->form()->getPhpValues();
        $order = $values['edit_post']['order'];
        self::assertIsString($order);
        $values['edit_post']['order'] = $order.',n-0';
        $values['edit_post']['crosspostInstagram'] = '1';
        $this->client->request('POST', '/p/'.$post->getPublicId().'/edit', $values, ['edit_post' => ['media' => [$this->mp4()]]]);
        self::assertResponseRedirects('/p/'.$post->getPublicId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Envoi vers Instagram dès que la vidéo sera prête.');
        self::assertSame([], FakeInstagram::$containers, 'Rien ne part avant que la vidéo soit prête.');

        $video = array_first(array_filter($this->reload($post)->getMedia()->toArray(), static fn (\App\Core\Domain\Media\MediaAttachment $m): bool => $m->isVideo()));
        self::assertInstanceOf(\App\Core\Domain\Media\MediaAttachment::class, $video);
        self::getContainer()->get(ProcessVideoHandler::class)(new ProcessVideo($video->getId()->toRfc4122()));

        $published = FakeInstagram::publishedContainers();
        self::assertCount(1, $published);
        self::assertSame('CAROUSEL', $published[0]['params']['media_type'] ?? null, 'La photo et la nouvelle vidéo.');
        self::assertSame(CrosspostStatus::Published, $this->crosspostOf($this->reload($post))->getStatus());
    }

    public function testAPhotoGoesToInstagramAsJpegWithinTheAcceptedProportions(): void
    {
        $this->login($this->connected('camille'));
        $crawler = $this->client->request('GET', '/compose');
        $form = $crawler->selectButton('Publier')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['compose_post'] ?? null);
        $values['compose_post']['caption'] = 'Coucher de soleil avec @alice@remote.test, @camille et ig:@natgeo #mer';
        $values['compose_post']['altTexts'] = ['Soleil sur la mer'];
        $values['compose_post']['crosspostInstagram'] = '1';
        // Photo très verticale (2:5) : complétée de bandes jusqu'à 4:5, sans recadrage.
        $this->client->request('POST', '/compose', $values, ['compose_post' => ['media' => [$this->jpeg(400, 1000)]]]);
        self::assertResponseRedirects();
        $post = $this->lastPost();

        $published = FakeInstagram::publishedContainers();
        self::assertCount(1, $published);
        $params = $published[0]['params'];
        self::assertStringEndsWith('.jpg', $params['image_url'] ?? '');
        self::assertStringStartsWith('http://localhost/m/crosspost/', $params['image_url'] ?? '');
        self::assertSame('Coucher de soleil avec alice@remote.test, camille@localhost et @natgeo #mer', $params['caption'] ?? null, 'Adresses du fédivers et d’ici en texte simple ; le compte Instagram devient une vraie mention.');
        self::assertSame('Soleil sur la mer', $params['alt_text'] ?? null);
        $image = $published[0]['image'];
        self::assertNotNull($image);
        self::assertEqualsWithDelta(0.8, $image['width'] / $image['height'], 0.01);

        $crosspost = $this->crosspostOf($post);
        self::assertSame(CrosspostStatus::Published, $crosspost->getStatus());
        self::assertSame('https://www.instagram.com/p/media-1/', $crosspost->getPermalink());
        self::assertDirectoryDoesNotExist(TestStorage::dir('public/crosspost/').$crosspost->getId()->toBase58(), 'Copies temporaires supprimées.');

        $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertSelectorTextContains('.crosspost-status', 'Publiée sur Instagram');
        self::assertSelectorExists('.crosspost-status a[href="https://www.instagram.com/p/media-1/"]');

        // Sans la case : rien n'est envoyé.
        $values['compose_post']['crosspostInstagram'] = '0';
        unset($values['compose_post']['crosspostInstagram']);
        $this->client->request('POST', '/compose', $values, ['compose_post' => ['media' => [$this->jpeg()]]]);
        self::assertCount(1, FakeInstagram::publishedContainers());
    }

    public function testACarouselWaitsForItsVideoThenIsPublished(): void
    {
        $camille = $this->connected('camille');
        $post = self::getContainer()->get(PostComposer::class)->publish($camille->getAccount(), 'Week-end', [
            ['file' => $this->jpeg(1200, 900), 'alt' => 'Plage'],
            ['file' => $this->jpeg(600, 900), 'alt' => null],
            ['file' => new File($this->mp4()->getPathname()), 'alt' => null],
        ], crosspost: [CrosspostTarget::Instagram]);
        self::assertSame([], FakeInstagram::$containers, 'Rien ne part avant que la vidéo soit prête.');

        $video = array_first(array_filter($post->getMedia()->toArray(), static fn ($m): bool => $m->isVideo()));
        self::assertInstanceOf(\App\Core\Domain\Media\MediaAttachment::class, $video);
        FakeInstagram::$videoChecks = 2;
        self::getContainer()->get(ProcessVideoHandler::class)(new ProcessVideo($video->getId()->toRfc4122()));

        $published = FakeInstagram::publishedContainers();
        self::assertCount(1, $published);
        self::assertSame('CAROUSEL', $published[0]['params']['media_type'] ?? null);
        $children = explode(',', $published[0]['params']['children'] ?? '');
        self::assertCount(3, $children);
        $items = array_map(static fn (string $id): array => FakeInstagram::$containers[$id], $children);
        self::assertSame('true', $items[0]['params']['is_carousel_item'] ?? null);
        self::assertSame('Plage', $items[0]['params']['alt_text'] ?? null);
        self::assertSame('VIDEO', $items[2]['params']['media_type'] ?? null);
        self::assertStringEndsWith('.mp4', $items[2]['params']['video_url'] ?? '');
        // Toutes les photos sur les proportions de la première (4:3), que le carrousel impose.
        foreach ([0, 1] as $i) {
            $image = $items[$i]['image'];
            self::assertNotNull($image);
            self::assertEqualsWithDelta(4 / 3, $image['width'] / $image['height'], 0.01);
        }
        self::assertSame(CrosspostStatus::Published, $this->crosspostOf($this->reload($post))->getStatus());
    }

    public function testStoriesAndReelsFollowInstagramRules(): void
    {
        $camille = $this->connected('camille');
        [$story] = self::getContainer()->get(StoryComposer::class)->publish($camille->getAccount(), [new File($this->jpeg(1000, 1000)->getPathname())], crosspost: [CrosspostTarget::Instagram]);
        $published = FakeInstagram::publishedContainers();
        self::assertCount(1, $published);
        self::assertSame('STORIES', $published[0]['params']['media_type'] ?? null);
        $image = $published[0]['image'];
        self::assertNotNull($image);
        self::assertEqualsWithDelta(9 / 16, $image['width'] / $image['height'], 0.01, 'Story en 9:16, avec des bandes.');
        self::assertArrayNotHasKey('caption', $published[0]['params']);
        self::assertSame(CrosspostStatus::Published, self::getContainer()->get(InstagramCrosspostRepository::class)->forStory($story)?->getStatus());

        // L'auteur voit que la story est en ligne sur Instagram : dans « Mes stories » et dans la visionneuse.
        $this->login($this->reloadUser($camille));
        $this->client->request('GET', '/stories/mine');
        self::assertSelectorTextContains('#story-'.$story->getPublicId().' .crosspost-status', 'Publiée sur Instagram');
        self::assertSelectorExists('#story-'.$story->getPublicId().' .crosspost-status a[href^="https://www.instagram.com/"]');
        self::assertSelectorTextNotContains('#story-'.$story->getPublicId().' .crosspost-status', 'si vous la supprimez ici', 'Pas de suppression liée pour une story.');
        $this->client->request('GET', '/@camille/stories');
        self::assertStringContainsString('"instagram":{"status":"published"', (string) $this->client->getCrawler()->filter('[data-story-viewer-data-value]')->attr('data-story-viewer-data-value'), 'Visionneuse : état Instagram pour l’auteur.');

        // Une vidéo seule devient un Reel, qui doit durer au moins 3 secondes : refusée avant l'envoi.
        $post = self::getContainer()->get(PostComposer::class)->publish($this->reloadUser($camille)->getAccount(), 'Trop court', [['file' => new File($this->mp4()->getPathname()), 'alt' => null]], crosspost: [CrosspostTarget::Instagram]);
        $video = $post->getMedia()->first();
        self::assertNotFalse($video);
        self::getContainer()->get(ProcessVideoHandler::class)(new ProcessVideo($video->getId()->toRfc4122()));
        $crosspost = $this->crosspostOf($this->reload($post));
        self::assertSame(CrosspostStatus::Failed, $crosspost->getStatus());
        self::assertStringContainsString('Un Reel Instagram dure de 3 secondes à 15 minutes. Celle-ci dure 2 s.', (string) $crosspost->getError());
        self::assertCount(1, FakeInstagram::publishedContainers());
    }

    public function testAStoryWithTextsIsSentAsRendered(): void
    {
        $camille = $this->connected('camille');
        $overlay = sys_get_temp_dir().'/'.uniqid('overlay-', true).'.png';
        \Jcupitt\Vips\Image::black(1080, 1920, ['bands' => 4])->cast('uchar')->draw_rect([255, 255, 255, 255], 340, 900, 400, 120, ['fill' => true])->writeToFile($overlay);
        [$story] = self::getContainer()->get(StoryComposer::class)->publish(
            $camille->getAccount(),
            [new File($this->jpeg(1000, 1000)->getPathname())],
            crosspost: [CrosspostTarget::Instagram],
            layers: [StoryLayers::fromArray([['type' => 'text', 'content' => 'Chamonix']])],
            overlays: [0 => new File($overlay)],
        );

        // Envoyée une fois son rendu fait : la photo recadrée en 9:16 avec ses textes, sans bandes.
        self::assertNotNull($story->getMedia()?->getDerivative(\App\Core\Domain\Media\MediaAttachment::DERIVATIVE_STORY));
        $published = FakeInstagram::publishedContainers();
        self::assertCount(1, $published);
        self::assertSame('STORIES', $published[0]['params']['media_type'] ?? null);
        self::assertSame(['width' => 1080, 'height' => 1920], $published[0]['image']);
        self::assertSame(CrosspostStatus::Published, self::getContainer()->get(InstagramCrosspostRepository::class)->forStory($story)?->getStatus());
    }

    public function testAFailureIsExplainedAndCanBeRetried(): void
    {
        $camille = $this->login($this->connected('camille'));
        FakeInstagram::$nextContainerFails = true;
        $post = $this->publish($camille, 'Raté une fois');
        $crosspost = $this->crosspostOf($post);
        self::assertSame(CrosspostStatus::Failed, $crosspost->getStatus());
        self::assertStringContainsString('Instagram a refusé un média', (string) $crosspost->getError());

        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertSelectorTextContains('.crosspost-status', 'Échec de l’envoi vers Instagram');
        $this->client->submit($crawler->selectButton('Réessayer')->form());
        self::assertResponseRedirects('/p/'.$post->getPublicId());
        self::assertSame(CrosspostStatus::Published, $this->crosspostOf($this->reload($post))->getStatus());

        // Un autre compte ne peut pas relancer l'envoi.
        $this->login($this->register('hugo'));
        $this->client->request('POST', '/instagram/crossposts/'.$crosspost->getId()->toRfc4122().'/retry', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testARefusedTokenAsksToReconnect(): void
    {
        $camille = $this->login($this->connected('camille'));
        FakeInstagram::$token = 'jeton-revoque';
        $crosspost = $this->crosspostOf($this->publish($camille, 'Jeton révoqué'));
        self::assertSame(CrosspostStatus::Failed, $crosspost->getStatus());
        self::assertStringContainsString('reconnectez Instagram', (string) $crosspost->getError());

        $this->client->request('GET', '/settings/instagram');
        self::assertSelectorTextContains('.zip', 'À reconnecter');
        $this->client->request('GET', '/compose');
        self::assertSelectorNotExists('[data-controller="crosspost"]', 'Plus de case tant qu’Instagram n’est pas reconnecté.');
    }

    public function testTokensAreRenewedOnceAWeek(): void
    {
        $this->connected('camille');
        $handler = self::getContainer()->get(RefreshInstagramTokensHandler::class);
        $handler(new RefreshInstagramTokens());
        self::assertSame('jeton-long-1', $this->token(), 'Jeton récent : gardé.');

        self::getContainer()->get(\Doctrine\DBAL\Connection::class)->executeStatement('UPDATE instagram_connections SET refreshed_at = ?', [new \DateTimeImmutable('-8 days')->format('Y-m-d H:i:s')]);
        self::getContainer()->get('doctrine')->getManager()->clear();
        $handler(new RefreshInstagramTokens());
        self::assertSame('jeton-long-2', $this->token());
        self::assertSame('jeton-long-2', FakeInstagram::$token);
    }

    public function testInstagramIsReservedToAccountsAllowedToPublish(): void
    {
        $this->register('alice');
        $this->login($this->register('hugo', publisher: false));
        $this->client->request('GET', '/settings/instagram');
        self::assertResponseStatusCodeSame(403);
    }

    private function unifiedConnected(string $username): User
    {
        $user = $this->register($username);
        $connections = self::getContainer()->get(InstagramConnections::class);
        $connections->saveApp($user->getAccount(), '987650000111', 'secret-meta', '24680000222');
        FakeInstagram::$secret = 'secret-meta';
        $connections->connect($this->reloadUser($user)->getAccount(), FakeInstagram::CODE, 'http://localhost/reglages/instagram/retour');

        return $user;
    }

    private function connected(string $username): User
    {
        $user = $this->register($username);
        self::getContainer()->get(InstagramConnections::class)->connect($user->getAccount(), FakeInstagram::CODE, 'http://localhost/reglages/instagram/retour');

        return $user;
    }

    private function publish(User $author, string $caption): Post
    {
        return self::getContainer()->get(PostComposer::class)->publish($this->reloadUser($author)->getAccount(), $caption, [['file' => $this->jpeg(), 'alt' => null]], Visibility::Public, crosspost: [CrosspostTarget::Instagram]);
    }

    private function ownApp(): ?InstagramAppSettings
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $all = self::getContainer()->get(InstagramAppSettingsRepository::class)->findAll();

        return $all[0] ?? null;
    }

    private function connection(): ?InstagramConnection
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $all = self::getContainer()->get(InstagramConnectionRepository::class)->findAll();

        return $all[0] ?? null;
    }

    private function token(): string
    {
        $connection = $this->connection();
        self::assertInstanceOf(InstagramConnection::class, $connection);

        return self::getContainer()->get(InstagramVault::class)->decrypt($connection->getTokenEncrypted());
    }

    private function crosspostOf(Post $post): InstagramCrosspost
    {
        $crosspost = self::getContainer()->get(InstagramCrosspostRepository::class)->forPost($post);
        self::assertInstanceOf(InstagramCrosspost::class, $crosspost);

        return $crosspost;
    }

    private function lastPost(): Post
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $posts = self::getContainer()->get(PostRepository::class)->findBy([], ['publishedAt' => 'DESC'], 1);
        self::assertCount(1, $posts);

        return $posts[0];
    }

    private function reload(Post $post): Post
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $fresh = self::getContainer()->get(PostRepository::class)->find($post->getId());
        self::assertInstanceOf(Post::class, $fresh);

        return $fresh;
    }

    private function reloadUser(User $user): User
    {
        $fresh = self::getContainer()->get(\App\Core\Infrastructure\Doctrine\UserRepository::class)->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return $fresh;
    }
}
