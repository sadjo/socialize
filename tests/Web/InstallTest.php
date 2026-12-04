<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Tests\AppWebTestCase;

/**
 * « Installer l'app » : entrée du menu pour tout compte connecté, bouton d'installation directe (montré par le
 * navigateur quand il le peut) et procédure illustrée pour chaque appareil et navigateur.
 */
final class InstallTest extends AppWebTestCase
{
    public function testVisitorIsSentToLogin(): void
    {
        $this->client->request('GET', '/installer');

        self::assertResponseRedirects();
        self::assertStringContainsString('/connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheLoginScreenOffersTheInstallProcedureBelowTheLoginCard(): void
    {
        $crawler = $this->client->request('GET', '/connexion');

        self::assertResponseIsSuccessful();
        $section = $crawler->filter('.auth > details.install-login[data-controller="install"][data-install-compact-value="true"]');
        self::assertCount(1, $section, 'Procédure repliée, masquée dans l’application installée.');
        self::assertCount(1, $crawler->filter('.auth > section.auth-card + details.install-login'), 'Sous la carte « Connexion ».');
        self::assertStringContainsString('Installer l’app sur votre téléphone', $section->filter('summary')->text());
        self::assertCount(1, $section->filter('summary svg.i-phone'));
        self::assertCount(5, $section->filter('.install-guide[data-install-target="guide"]'));
        self::assertCount(5, $section->filter('button.install-pick'));
        self::assertCount(1, $section->filter('[data-install-target="direct"][hidden] button[data-action="install#install"]'));
        self::assertCount(1, $section->filter('a[href="/aide/installer-l-app"]'));
    }

    public function testAnyAccountFindsTheInstallPageInTheMenu(): void
    {
        $this->register('admin'); // Le premier compte de l'instance en est l'administrateur.
        $this->login($this->register('camille', publisher: false, importer: false));

        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.nav[href="/installer"] svg.i-phone .i-phone-arrow', 'Icône animée : un téléphone.');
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
