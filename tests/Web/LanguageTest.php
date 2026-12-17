<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Core\Domain\Account\Account;
use App\Core\Domain\Account\Language;
use App\Tests\AppWebTestCase;

/**
 * Langue de l'interface : navigateur, choix du visiteur (cookie), choix du compte ; e-mails dans la langue du compte.
 */
final class LanguageTest extends AppWebTestCase
{
    public function testTheBrowserLanguageIsUsedThenTheVisitorChoiceWins(): void
    {
        $this->client->request('GET', '/connexion', server: ['HTTP_ACCEPT_LANGUAGE' => '']);
        self::assertSelectorExists('html[lang="fr"]', 'Sans indication du navigateur : la langue de l’instance.');

        $this->client->request('GET', '/connexion', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9']);
        self::assertSelectorExists('html[lang="en"]');
        $this->client->request('GET', '/connexion', server: ['HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9']);
        self::assertSelectorExists('html[lang="fr"]', 'Langue non proposée : celle de l’instance.');

        // Choix du visiteur (cookie) : il passe avant le navigateur.
        $crawler = $this->client->request('GET', '/connexion', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US']);
        $form = $crawler->filter('form.lang-switch')->form();
        $this->client->request('POST', $form->getUri(), ['language' => 'fr', '_token' => $crawler->filter('form.lang-switch input[name="_token"]')->attr('value')], server: ['HTTP_REFERER' => 'http://localhost/connexion']);
        self::assertResponseRedirects('http://localhost/connexion');
        self::assertResponseHasCookie('lang');
        $this->client->request('GET', '/connexion', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US']);
        self::assertSelectorExists('html[lang="fr"]');
    }

    public function testAnAccountKeepsItsLanguageEverywhere(): void
    {
        $camille = $this->login($this->register('camille'));
        $crawler = $this->client->request('GET', '/');
        $form = $crawler->filter('form.lang-switch')->form();
        $this->client->request('POST', $form->getUri(), ['language' => 'en', '_token' => $crawler->filter('form.lang-switch input[name="_token"]')->attr('value')]);

        $account = self::getContainer()->get('doctrine')->getRepository(Account::class)->find($camille->getAccount()->getId());
        self::assertInstanceOf(Account::class, $account);
        self::assertSame(Language::English, $account->getLanguage());

        // Enregistré sur le compte : vaut sans cookie et quel que soit le navigateur.
        $this->client->getCookieJar()->expire('lang');
        $this->client->request('GET', '/', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr-FR']);
        self::assertSelectorExists('html[lang="en"]');

        // Jeton invalide : rien ne change.
        $this->client->request('POST', '/language', ['language' => 'fr', '_token' => 'x']);
        self::assertSame(Language::English, self::getContainer()->get('doctrine')->getRepository(Account::class)->find($camille->getAccount()->getId())?->getLanguage());
    }
}
