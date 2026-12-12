<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Application\Social\SocialActions;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Social\Follow;
use App\Core\Infrastructure\Doctrine\AccountRepository;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Core\Infrastructure\Doctrine\PushSubscriptionRepository;
use App\Media\Application\PostComposer;
use App\Media\Application\StoryComposer;
use App\Tests\AppWebTestCase;
use App\Tests\Federation\FakeFediverse;
use App\Tests\Support\FakePushSender;

/**
 * Notifications sur l'appareil (webapp) pour une personne connectée avec son compte Mastodon : celles qui naissent ici
 * (publications et stories des comptes d'ici qu'elle suit, J'aime, commentaires), tant qu'elle reste connectée.
 */
final class MastodonPushTest extends AppWebTestCase
{
    use ConnectsWithMastodon;

    protected function setUp(): void
    {
        parent::setUp();
        FakeMastodon::reset();
        FakeFediverse::$outbox = [];
        FakePushSender::$sent = [];
    }

    public function testAMastodonAccountReceivesTheNotificationsBornHereOnItsDevices(): void
    {
        $this->register('camille');
        // Une publication d'alice, importée à la connexion.
        FakeFediverse::$outbox = [['id' => 'https://remote.test/notes/1/activity', 'type' => 'Create', 'actor' => FakeFediverse::ALICE, 'object' => [
            'id' => 'https://remote.test/notes/1', 'type' => 'Note', 'attributedTo' => FakeFediverse::ALICE, 'content' => '<p>Lever de soleil</p>',
            'published' => new \DateTimeImmutable('-1 day')->format(\DATE_ATOM), 'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'attachment' => [['type' => 'Document', 'mediaType' => 'image/jpeg', 'url' => 'https://remote.test/media/1.jpg', 'width' => 1080, 'height' => 1350]],
        ]]];
        $this->connect();
        $alice = $this->alice();
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->persist(new Follow($alice, $this->camille()));
        $em->flush();

        // alice active les notifications dans la webapp, et choisit ce qu'elle reçoit.
        $crawler = $this->client->request('GET', '/notifications');
        $card = $crawler->filter('[data-controller="push"]');
        self::assertCount(1, $card);
        $this->client->request('POST', '/notifications/appareils', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => (string) $card->attr('data-push-token-value')], content: (string) json_encode([
            'endpoint' => 'https://push.example/telephone-alice', 'keys' => ['p256dh' => 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM', 'auth' => 'tBHItJI5svbpez7KI4CCXg'],
        ]));
        self::assertResponseIsSuccessful();
        self::assertCount(1, self::getContainer()->get(PushSubscriptionRepository::class)->findAll());
        $form = $this->client->request('GET', '/notifications')->selectButton('Enregistrer')->form();
        $stories = $form['notification_preferences[stories]'];
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $stories);
        $stories->untick();
        $this->client->submit($form);
        self::assertResponseRedirects('/notifications');

        // Nouvelle publication de camille, qu'elle suit : notifiée ; sa story, non (choix d'alice).
        $post = self::getContainer()->get(PostComposer::class)->publish($this->camille(), 'Brume du matin', [['file' => $this->jpeg(), 'alt' => null]]);
        self::getContainer()->get(StoryComposer::class)->publish($this->camille(), [$this->jpeg(1080, 1920)], 'Matin', \App\Core\Domain\Post\Visibility::Public);
        self::assertSame([[
            'endpoint' => 'https://push.example/telephone-alice',
            'payload' => ['title' => 'Nouvelle publication de Camille', 'body' => 'Brume du matin', 'url' => '/p/'.$post->getPublicId(), 'tag' => 'post-'.$post->getPublicId()],
        ]], FakePushSender::$sent);

        // camille aime et commente une publication d'alice.
        $mine = self::getContainer()->get(PostRepository::class)->findOneBy(['account' => $this->alice()]);
        self::assertNotNull($mine, 'Historique du compte importé à la connexion.');
        $social = self::getContainer()->get(SocialActions::class);
        $social->toggleLike($this->camille(), $mine);
        $social->comment($this->camille(), $mine, 'Très belle !');
        $titles = array_map(static fn (array $s): string => $s['payload']['title'], $this->sent());
        self::assertSame(['Nouvelle publication de Camille', 'Camille a aimé votre publication', 'Camille a commenté votre publication'], $titles);

        // Déconnectée : plus rien n'est envoyé sur ses appareils.
        $this->client->request('GET', '/deconnexion');
        self::getContainer()->get(PostComposer::class)->publish($this->camille(), 'Midi', [['file' => $this->jpeg(), 'alt' => null]]);
        self::assertCount(3, $this->sent());
    }

    /**
     * Notifications envoyées (relues à chaque appel).
     *
     * @return list<array{endpoint: string, payload: array{title: string, body: string, url: string, tag: string}}>
     *
     * @phpstan-impure
     */
    private function sent(): array
    {
        return FakePushSender::$sent;
    }

    private function alice(): Account
    {
        $alice = self::getContainer()->get(AccountRepository::class)->findOneBy(['username' => 'alice', 'domain' => 'remote.test']);
        self::assertInstanceOf(Account::class, $alice);

        return $alice;
    }

    private function camille(): Account
    {
        $camille = self::getContainer()->get(AccountRepository::class)->findLocal('camille');
        self::assertInstanceOf(Account::class, $camille);

        return $camille;
    }
}
