<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Tests\AppWebTestCase;

/**
 * « Installer l'app » : entrée du menu pour tout compte connecté, lien de l'écran de connexion vers la procédure en
 * plein écran, bouton d'installation directe (montré par le navigateur quand il le peut) et procédure illustrée pour
 * chaque appareil et navigateur.
 */
final class InstallTest extends AppWebTestCase
{
    public function testTheLoginScreenLinksToAFullPageProcedureWithAWayBack(): void
    {
        $crawler = $this->client->request('GET', '/connexion');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.auth > section.auth-card + a.install-login[href="/installer"]'), 'Sous la carte « Connexion ».');
        $link = $crawler->filter('a.install-login');
        self::assertStringContainsString('Installer l’app sur votre téléphone', $link->text());
        self::assertCount(1, $link->filter('svg.i-phone'));

        // Le clic ouvre la procédure en plein écran : sans menu, avec le retour à la connexion.
        $crawler = $this->client->click($link->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Installer l’app');
        self::assertSelectorExists('main.install-page [data-controller="install"]');
        self::assertSelectorNotExists('a.nav', 'Pas de menu pour un visiteur.');
        self::assertCount(5, $crawler->filter('.install-guide[data-install-target="guide"]'));
        self::assertCount(5, $crawler->filter('button.install-pick'));
        self::assertSelectorExists('[data-install-target="direct"][hidden] button[data-action="install#install"]');
        self::assertSelectorExists('h1 a.help-q[href="/aide/installer-l-app"]');

        $back = $crawler->filter('.install-top a.btn');
        self::assertStringContainsString('Retour à la connexion', $back->text());
        $this->client->click($back->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Connexion');
    }

    public function testAnyAccountFindsTheInstallPageInTheMenu(): void
    {
        $this->register('admin'); // Le premier compte de l'instance en est l'administrateur.
        $this->login($this->register('camille', publisher: false, importer: false));

        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.nav[href="/installer"] svg.i-phone .i-phone-arrow', 'Icône animée : un téléphone.');
        self::assertSelectorExists('a.nav.install-nav[href="/installer"]', 'Entrée masquée dans l’application installée (app.css).');
        self::assertSelectorNotExists('a.nav[href^="/admin"]', 'Le menu « Installer l’app » ne dépend pas de l’administration.');

        $crawler = $this->client->click($crawler->filter('a.nav[href="/installer"]')->first()->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Installer l’app');
        self::assertSelectorExists('a.nav.on[href="/installer"][aria-current="page"]');
        self::assertSelectorExists('[data-controller="install"]');
        self::assertSelectorExists('[data-install-target="direct"][hidden] button[data-action="install#install"]', 'Bouton direct caché tant que le navigateur ne propose pas l’installation.');

        foreach (['ios-safari', 'ios-chrome', 'ios-brave', 'android-chrome', 'android-brave'] as $key) {
            [$platform, $browser] = explode('-', $key);
            $guide = $crawler->filter(\sprintf('.install-guide[data-key="%s"][data-install-platform="%s"][data-install-browser="%s"]', $key, $platform, $browser));
            self::assertCount(1, $guide, $key);
            self::assertGreaterThanOrEqual(4, $guide->filter('li.install-step')->count(), $key);
            self::assertCount($guide->filter('li.install-step')->count(), $guide->filter('li.install-step svg.sc[role="img"][aria-label]'), $key.' : une illustration décrite par étape.');
        }
        self::assertSelectorExists('.install-guide[data-key="ios-safari"] svg[aria-label*="Partager"] .hl');
        // Chrome sur iPhone : si « Sur l'écran d'accueil » manque, secours par Safari.
        $chrome = $crawler->filter('.install-guide[data-key="ios-chrome"] .install-fallback');
        self::assertCount(1, $chrome->filter('button[data-controller="copy"][data-copy-text-value="http://localhost/"]'));
        self::assertCount(1, $chrome->filter('button[data-action="install#chooseBrowser"][data-install-browser-param="safari"]'));
        // Brave sur iPhone n'installe pas l'application : copie de l'adresse, puis Safari.
        $brave = $crawler->filter('.install-guide[data-key="ios-brave"]');
        self::assertStringContainsString('Safari', $brave->filter('p.muted')->text());
        self::assertCount(1, $brave->filter('button[data-controller="copy"][data-action="copy#copy"][data-copy-text-value="http://localhost/"]'));
        self::assertStringNotContainsString('Partager…', $brave->text(), 'Plus de passage par le menu de Brave.');

        // Choix en deux temps, avec logos : le téléphone, puis le navigateur (Safari seulement sur iPhone et iPad).
        foreach (['ios', 'android'] as $platform) {
            self::assertSelectorExists(\sprintf('button.install-pick[data-action="install#choosePlatform"][data-install-platform-param="%s"] svg.install-logo', $platform));
        }
        foreach (['safari' => 'ios', 'chrome' => 'ios android', 'brave' => 'ios android'] as $browser => $platforms) {
            self::assertSelectorExists(\sprintf('button.install-pick[data-action="install#chooseBrowser"][data-install-browser-param="%s"][data-platforms="%s"] svg.install-logo', $browser, $platforms));
        }
        self::assertSelectorExists('h1 a.help-q[href="/aide/installer-l-app"]', 'Le « ? » mène au chapitre d’aide de l’installation.');
    }

    public function testTheHelpExplainsEachInstallProcedure(): void
    {
        $this->client->request('GET', '/aide/installer-l-app');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Installer l\'app sur son téléphone');
        foreach (['Safari sur iPhone', 'Chrome sur iPhone', 'Brave sur iPhone', 'Chrome sur Android', 'Brave sur Android'] as $title) {
            self::assertAnySelectorTextContains('h3', $title);
        }
    }
}
