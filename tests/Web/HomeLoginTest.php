<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Tests\AppWebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Instance réservée aux comptes (temporaire, HOME_LOGIN_ONLY=1).
 */
final class HomeLoginTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        $_SERVER['HOME_LOGIN_ONLY'] = $_ENV['HOME_LOGIN_ONLY'] = '1';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $_SERVER['HOME_LOGIN_ONLY'] = $_ENV['HOME_LOGIN_ONLY'] = '0';
        parent::tearDown();
    }

    public function testVisitorsSeeOnlyTheLoginFormOnTheHomePage(): void
    {
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('main.auth-page form[action="/login"] input[name="identifier"]');
        self::assertSelectorNotExists('nav.side', 'Pas de menu de gauche.');
        self::assertSelectorNotExists('header.mtop');
        self::assertSelectorTextSame('main.auth-page > .auth-version', 'dev', 'Version sous le formulaire.');

        $this->register('camille', password: 'mot-de-passe-solide');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['identifier' => 'camille', 'password' => 'mot-de-passe-solide']));
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorExists('nav.side', 'Connecté : l’accueil habituel, avec le menu.');
    }

    public function testPublicFeedsAndRegistrationAreClosedToVisitors(): void
    {
        foreach (['/local', '/federated', '/search', '/search?q=@alice@remote.test', '/signup', '/login'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/', message: $path);
        }

        // Profil public consultable, sans menu (ni à gauche, ni en bas sur mobile) ni lien vers les pages fermées.
        $camille = $this->register('camille');
        $this->client->request('GET', '/@camille');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.app.no-menu');
        self::assertSelectorNotExists('nav.side');
        self::assertSelectorNotExists('nav.tabbar');
        foreach (['/local', '/federated', '/search', '/signup', '/login'] as $closed) {
            self::assertSelectorNotExists(\sprintf('a[href="%s"]', $closed), $closed);
        }
        self::assertSelectorNotExists('header.mtop', 'Profil public : ni logo ni bouton de connexion.');
        self::assertSelectorTextContains('footer.powered', 'Propulsé par socialize');

        $this->login($camille);
        $this->client->request('GET', '/local');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('nav.side a[href="/local"]', 'Connecté : fils publics accessibles.');
        $this->client->request('GET', '/federated');
        self::assertResponseRedirects('/?fil=federe', Response::HTTP_MOVED_PERMANENTLY, 'Ancien fil fédéré : onglet Fédéré de Publications.');
        $this->client->request('GET', '/search');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/@camille');
        self::assertSelectorExists('nav.side', 'Connecté : le menu revient sur les profils.');
    }

    public function testALoginErrorIsShownOnTheHomePage(): void
    {
        $this->register('camille', password: 'mot-de-passe-solide');
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['identifier' => 'camille', 'password' => 'mauvais-mot-de-passe']));
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorExists('main.auth-page .form-errors li');
        self::assertInputValueSame('identifier', 'camille', 'Identifiant prérempli.');

        // Page protégée : renvoi vers la connexion, donc vers l'accueil.
        $this->client->request('GET', '/compose');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertResponseRedirects('/');
    }
}
