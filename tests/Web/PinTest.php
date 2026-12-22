<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Core\Application\Post\PostArchiver;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\Visibility;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Media\Application\PostComposer;
use App\Tests\AppWebTestCase;

final class PinTest extends AppWebTestCase
{
    public function testAPinnedPostOpensTheProfileGridOnce(): void
    {
        $camille = $this->register('camille');
        $old = $this->publish($camille->getAccount(), 'La plus ancienne', Visibility::Public);
        $middle = $this->publish($camille->getAccount(), 'Celle du milieu', Visibility::Public);
        $recent = $this->publish($camille->getAccount(), 'La plus récente', Visibility::Public);

        $this->login($camille);
        $crawler = $this->client->request('GET', '/p/'.$old->getPublicId());
        $this->client->submit($crawler->selectButton('Épingler sur le profil')->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Publication épinglée');
        self::assertTrue($this->reload($old)->isPinned());
        self::assertSelectorExists('button:contains("Désépingler du profil")');

        // Un visiteur voit l'épinglée en tête, marquée d'une punaise, puis les autres sans doublon.
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/@camille');
        self::assertResponseIsSuccessful();
        $tiles = $crawler->filter('.grid3 .gt');
        self::assertCount(3, $tiles);
        self::assertSame(
            ['post-'.$old->getPublicId(), 'post-'.$recent->getPublicId(), 'post-'.$middle->getPublicId()],
            $tiles->each(static fn ($a): string => (string) parse_url((string) $a->attr('href'), \PHP_URL_FRAGMENT)),
        );
        self::assertCount(1, $crawler->filter('.grid3 .gt .gpin'));
        self::assertCount(1, $tiles->eq(0)->filter('.gpin'));
        self::assertSelectorTextContains('.stats', '3 publications');

        // Désépinglée, elle reprend sa place chronologique.
        $this->login($camille);
        $crawler = $this->client->request('GET', '/p/'.$old->getPublicId());
        $this->client->submit($crawler->selectButton('Désépingler du profil')->form());
        self::assertFalse($this->reload($old)->isPinned());
        $crawler = $this->client->request('GET', '/@camille');
        self::assertSelectorNotExists('.grid3 .gpin');
        self::assertStringContainsString($old->getPublicId(), (string) $crawler->filter('.grid3 .gt')->last()->attr('href'));
    }

    public function testNoMoreThanThreePinnedPosts(): void
    {
        $camille = $this->register('camille');
        $posts = [];
        for ($i = 1; $i <= 4; ++$i) {
            $posts[] = $this->publish($camille->getAccount(), 'Photo '.$i, Visibility::Public);
        }

        $this->login($camille);
        foreach ($posts as $post) {
            $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
            $this->client->submit($crawler->selectButton('Épingler sur le profil')->form());
            $this->client->followRedirect();
        }
        self::assertSelectorTextContains('.flash.error', 'Trois publications sont déjà épinglées');
        self::assertFalse($this->reload($posts[3])->isPinned());

        // La dernière épinglée passe devant.
        $crawler = $this->client->request('GET', '/@camille');
        self::assertCount(3, $crawler->filter('.grid3 .gt .gpin'));
        self::assertStringContainsString($posts[2]->getPublicId(), (string) $crawler->filter('.grid3 .gt')->first()->attr('href'));
    }

    public function testAPinnedPostFollowsItsVisibilityAndLeavesTheTopWhenArchived(): void
    {
        $camille = $this->register('camille');
        $private = $this->publish($camille->getAccount(), 'Pour mes abonnés', Visibility::Followers);
        $this->publish($camille->getAccount(), 'Pour tout le monde', Visibility::Public);

        $this->login($camille);
        $crawler = $this->client->request('GET', '/p/'.$private->getPublicId());
        $this->client->submit($crawler->selectButton('Épingler sur le profil')->form());
        self::assertTrue($this->reload($private)->isPinned());

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/@camille');
        self::assertCount(1, $crawler->filter('.grid3 .gt'), 'Épinglée, elle reste réservée aux abonnés.');
        self::assertSelectorNotExists('.grid3 .gpin');

        self::getContainer()->get(PostArchiver::class)->archive($this->reload($private));
        self::assertFalse($this->reload($private)->isPinned(), 'Archivée, elle n’est plus épinglée.');
    }

    public function testOnlyTheAuthorPinsWithAValidToken(): void
    {
        $camille = $this->register('camille');
        $post = $this->publish($camille->getAccount(), 'À moi', Visibility::Public);

        $this->login($this->register('hugo'));
        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertCount(0, $crawler->selectButton('Épingler sur le profil'));
        $this->client->request('POST', '/p/'.$post->getPublicId().'/pin', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        $this->login($camille);
        $this->client->request('POST', '/p/'.$post->getPublicId().'/pin', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->reload($post)->isPinned());
    }

    public function testPinnedTextPostsOpenTheTextsTab(): void
    {
        $camille = $this->register('camille');
        $first = self::getContainer()->get(PostComposer::class)->publish($camille->getAccount(), 'Premier texte', [], Visibility::Public);
        self::getContainer()->get(PostComposer::class)->publish($camille->getAccount(), 'Second texte', [], Visibility::Public);

        $this->login($camille);
        $crawler = $this->client->request('GET', '/p/'.$first->getPublicId());
        $this->client->submit($crawler->selectButton('Épingler sur le profil')->form());

        $crawler = $this->client->request('GET', '/@camille/texts');
        $cards = $crawler->filter('.ptexts .tcard');
        self::assertCount(2, $cards);
        self::assertStringContainsString('Premier texte', $cards->first()->text());
        self::assertStringContainsString('Épinglée', $cards->first()->text());
    }

    private function publish(Account $author, string $caption, Visibility $visibility): Post
    {
        return self::getContainer()->get(PostComposer::class)->publish($author, $caption, [['file' => $this->jpeg(200, 250), 'alt' => null]], $visibility);
    }

    private function reload(Post $post): Post
    {
        self::getContainer()->get('doctrine')->getManager()->clear();

        return self::getContainer()->get(PostRepository::class)->findByPublicId($post->getPublicId()) ?? throw new \LogicException();
    }
}
