<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Tests\AppWebTestCase;
use App\Web\Http\LegacyPathRedirect;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anciennes adresses françaises (avant le passage des chemins en anglais) : redirigées, pour les liens déjà partagés.
 */
final class LegacyPathRedirectTest extends AppWebTestCase
{
    public function testOldAddressesLeadToTheNewOnes(): void
    {
        $this->client->request('GET', '/connexion');
        self::assertResponseRedirects('/login', Response::HTTP_MOVED_PERMANENTLY);

        // Paramètres de l'adresse gardés (lien de réinitialisation reçu par e-mail).
        $this->client->request('GET', '/mot-de-passe/nouveau?token=abc');
        self::assertResponseRedirects('/reset-password?token=abc', Response::HTTP_MOVED_PERMANENTLY);

        $this->client->request('GET', '/@camille/a-la-une/xyz');
        self::assertResponseRedirects('/@camille/highlights/xyz', Response::HTTP_MOVED_PERMANENTLY);
        $this->client->request('GET', '/lien/0123456789abcdef0123456789abcdef/apercu.jpg');
        self::assertResponseRedirects('/link/0123456789abcdef0123456789abcdef/preview.jpg', Response::HTTP_MOVED_PERMANENTLY);

        // Envoi d'un formulaire : 308, la méthode et le contenu sont gardés.
        $this->client->request('POST', '/p/abc/supprimer');
        self::assertResponseRedirects('/p/abc/delete', Response::HTTP_PERMANENTLY_REDIRECT);

        // Adresse inconnue : toujours 404.
        $this->client->request('GET', '/nulle-part');
        self::assertResponseStatusCodeSame(404);
    }

    public function testFederationAndOauthAddressesAreUnchanged(): void
    {
        $redirect = new LegacyPathRedirect();
        foreach (['/users/camille', '/users/camille/inbox', '/inbox', '/.well-known/webfinger', '/p/abc', '/c/abc', '/p/abc/v2', '/connexion/mastodon/retour', '/reglages/instagram/retour'] as $path) {
            self::assertNull($redirect->target($path), $path);
        }
        $this->client->request('GET', '/.well-known/nodeinfo');
        self::assertResponseIsSuccessful();
    }
}
