<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Core\Domain\Account\User;
use App\Tests\AppWebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Plusieurs comptes connectés à la fois : ajout depuis l'écran de connexion, bascule et déconnexion.
 */
final class LinkedAccountsTest extends AppWebTestCase
{
    public function testAnotherAccountIsAddedThenSwitchedTo(): void
    {
        $this->login($this->register('camille'));
        $this->register('hugo', password: 'mot-de-passe-de-hugo');

        // Le menu ouvre la fenêtre des comptes : le compte actif et l'ajout d'un autre.
        $this->client->request('GET', '/');
        self::assertSelectorExists('nav.side button[popovertarget="account-menu"]');
        self::assertSelectorExists('dialog.mobile-menu button[popovertarget="account-menu"]');
        // Barre du bas : un appui long sur l'avatar ouvre la même fenêtre ; un toucher bref mène au profil.
        self::assertSelectorExists('.tabbar a.tab-avatar[href="/@camille"][data-controller="long-press"][data-long-press-popover-value="account-menu"]');
        self::assertSelectorTextContains('#account-menu .opt.current', '@camille');
        self::assertSelectorExists('#account-menu a[href="/connexion?ajout=1"]');
        self::assertSelectorNotExists('#account-menu form[action$="/basculer"]');
        self::assertSelectorTextContains('nav.side a[href="/deconnexion"]', 'Déconnexion');

        // Déjà connecté : /connexion ne s'ouvre que pour ajouter un compte.
        $this->client->request('GET', '/connexion');
        self::assertResponseRedirects('/');
        $this->client->request('GET', '/connexion?ajout=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ajouter un compte');
        self::assertSelectorTextContains('.auth-card', 'Annuler et rester sur @camille');
        self::assertSelectorNotExists('.install-login');
        self::assertSelectorNotExists('.auth-card a[href="/inscription"]');

        // Mauvais mot de passe : l'erreur s'affiche, camille reste connectée.
        $this->client->submitForm('Se connecter', ['identifier' => 'hugo', 'password' => 'mauvais']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.form-errors', 'Identifiants invalides');
        self::assertSelectorTextContains('h1', 'Ajouter un compte');

        $this->client->submitForm('Se connecter', ['identifier' => 'hugo', 'password' => 'mot-de-passe-de-hugo']);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorExists('nav.side a[href="/@hugo"]', 'hugo est le compte actif.');
        self::assertSelectorTextContains('#account-menu .opt.current', '@hugo');
        self::assertSelectorTextContains('#account-menu form[action$="/basculer"]', '@camille', 'camille reste connectée.');
        self::assertSelectorTextContains('nav.side a[href="/deconnexion"]', 'Tout déconnecter');

        // Bascule vers camille, sans mot de passe ; hugo passe dans la liste.
        $this->client->submit($this->client->getCrawler()->filter('#account-menu form[action$="/basculer"]')->form());
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorExists('nav.side a[href="/@camille"]');
        self::assertSelectorTextContains('main', 'Vous utilisez maintenant le compte @camille.');
        self::assertSelectorTextContains('#account-menu form[action$="/basculer"]', '@hugo');
        self::assertSelectorCount(1, '#account-menu form[action$="/basculer"]');

        // Déconnexion : tous les comptes le sont.
        $this->client->request('GET', '/deconnexion');
        $this->client->request('GET', '/reglages');
        self::assertResponseRedirects('/connexion');
    }

    public function testAKeptAccountIsDisconnectedOnItsOwn(): void
    {
        $this->register('camille');
        $this->login($this->register('hugo'));
        $this->addAccount('camille');

        $this->client->request('GET', '/');
        self::assertSelectorExists('#account-menu button[aria-label="Déconnecter @hugo"]');
        $this->client->submit($this->client->getCrawler()->filter('#account-menu form[action$="/retirer"]')->form());
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Le compte @hugo est déconnecté.');
        self::assertSelectorNotExists('#account-menu form[action$="/basculer"]');
        self::assertSelectorExists('nav.side a[href="/@camille"]', 'Le compte actif ne change pas.');
    }

    public function testAKeptAccountWhosePasswordChangedMustLogInAgain(): void
    {
        $this->login($this->register('hugo'));
        $this->register('camille');
        $this->addAccount('camille');

        // Mot de passe de hugo changé depuis un autre appareil : il ne suffit plus de basculer.
        $this->client->request('GET', '/');
        $form = $this->client->getCrawler()->filter('#account-menu form[action$="/basculer"]')->form();
        $container = self::getContainer();
        $em = $container->get('doctrine.orm.entity_manager');
        $hugo = $em->getRepository(User::class)->findOneBy(['email' => 'hugo@exemple.test']);
        self::assertInstanceOf(User::class, $hugo);
        $hugo->changePassword($container->get(UserPasswordHasherInterface::class)->hashPassword($hugo, 'nouveau-mot-de-passe'));
        $em->flush();

        $this->client->submit($form);
        self::assertResponseRedirects('/connexion?ajout=1');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Ce compte n’est plus connecté');
        $this->client->request('GET', '/');
        self::assertSelectorExists('nav.side a[href="/@camille"]', 'Le compte actif ne change pas.');
        self::assertSelectorNotExists('#account-menu form[action$="/basculer"]', 'Le compte caduc est oublié.');
    }

    public function testStayingLoggedInFollowsEachAccount(): void
    {
        $this->register('hugo');
        $this->register('camille');
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['identifier' => 'hugo', 'password' => 'mot-de-passe-solide', '_remember_me' => true]);
        self::assertBrowserHasCookie('REMEMBERME');

        // camille sans « Rester connecté » : le cookie de hugo est effacé, il la remplacerait par hugo plus tard.
        $this->client->request('GET', '/connexion?ajout=1');
        $this->client->submitForm('Se connecter', ['identifier' => 'camille', 'password' => 'mot-de-passe-solide', '_remember_me' => false]);
        self::assertResponseRedirects('/');
        self::assertBrowserNotHasCookie('REMEMBERME');

        // Retour à hugo : son choix « Rester connecté » est rétabli.
        $this->client->request('GET', '/');
        $this->client->submit($this->client->getCrawler()->filter('#account-menu form[action$="/basculer"]')->form());
        self::assertResponseRedirects('/');
        self::assertBrowserHasCookie('REMEMBERME');
    }

    public function testSwitchingRequiresAValidToken(): void
    {
        $this->login($this->register('hugo'));
        $this->register('camille');
        $this->addAccount('camille');

        $this->client->request('GET', '/');
        $action = $this->client->getCrawler()->filter('#account-menu form[action$="/basculer"]')->attr('action');
        $this->client->request('POST', (string) $action, ['_token' => 'faux']);
        $this->client->followRedirect();
        self::assertSelectorExists('nav.side a[href="/@camille"]');
    }

    private function addAccount(string $username): void
    {
        $this->client->request('GET', '/connexion?ajout=1');
        $this->client->submitForm('Se connecter', ['identifier' => $username, 'password' => 'mot-de-passe-solide']);
        self::assertResponseRedirects('/');
    }
}
