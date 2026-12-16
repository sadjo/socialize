<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\AppWebTestCase;
use App\Tests\Federation\FakeFediverse;

/**
 * Compte Mastodon ajouté aux comptes connectés : bascule, puis révocation de son jeton à la déconnexion.
 */
final class MastodonLinkedAccountTest extends AppWebTestCase
{
    use ConnectsWithMastodon;

    protected function setUp(): void
    {
        parent::setUp();
        FakeMastodon::reset();
        FakeFediverse::$outbox = [];
    }

    public function testAMastodonAccountIsAddedAndRevokedAtLogout(): void
    {
        $this->login($this->register('hugo'));

        $crawler = $this->client->request('GET', '/connexion?ajout=1');
        self::assertSelectorNotExists('#auth-panel-mastodon a[data-mastodon-server-target="signup"]', 'Pas de création de compte en ajoutant un compte.');
        $this->client->submit($crawler->selectButton('Continuer sur Mastodon')->form(['username' => 'alice']));
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->client->request('GET', '/connexion/mastodon/retour?'.http_build_query(['code' => FakeMastodon::CODE, 'state' => $query['state'] ?? '']));
        self::assertResponseRedirects('/');

        $this->client->request('GET', '/');
        self::assertSelectorTextContains('#account-menu .opt.current', '@alice@remote.test');
        self::assertSelectorTextContains('#account-menu form[action$="/basculer"]', '@hugo');

        // Retour à hugo : le compte Mastodon reste connecté, sans nouvelle autorisation.
        $this->client->submit($this->client->getCrawler()->filter('#account-menu form[action$="/basculer"]')->form());
        $this->client->followRedirect();
        self::assertSelectorExists('nav.side a[href="/@hugo"]');
        self::assertSelectorTextContains('#account-menu form[action$="/basculer"]', '@alice@remote.test');
        self::assertNotNull($this->mastodonUser()->getTokenEncrypted(), 'Pas de révocation en basculant.');

        // Déconnexion de tous les comptes : le jeton Mastodon gardé est révoqué lui aussi.
        $this->client->request('GET', '/deconnexion');
        $revoked = FakeMastodon::requestsTo('POST', '/oauth/revoke');
        self::assertCount(1, $revoked);
        self::assertSame(FakeMastodon::TOKEN, $revoked[0]['body']['token'] ?? null);
    }

    public function testAMastodonLoginErrorKeepsTheAddingMode(): void
    {
        $this->login($this->register('hugo'));

        $this->client->request('GET', '/connexion/mastodon/retour?state=perdu&code=x');
        self::assertResponseRedirects('/connexion?onglet=mastodon&ajout=1');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Ajouter un compte');
    }
}
