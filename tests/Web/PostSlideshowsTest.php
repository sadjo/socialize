<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Core\Application\Slideshow\Slideshows;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Slideshow\Slideshow;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Media\Application\PostComposer;
use App\Tests\AppWebTestCase;
use App\Web\Slideshow\SlideshowSettings;

/**
 * Diaporamas choisis depuis les écrans de création et de modification d'une publication.
 */
final class PostSlideshowsTest extends AppWebTestCase
{
    public function testANewPostIsAddedToTheTickedSlideshows(): void
    {
        $camille = $this->login($this->register('camille'));
        $older = $this->publish($camille->getAccount(), 'Ancienne');
        $holidays = $this->slideshow($camille->getAccount(), 'Vacances', [$older], ['from' => '2020-07-01', 'to' => '2020-08-31']);
        $family = $this->slideshow($camille->getAccount(), 'Famille', [$older]);
        $videos = $this->slideshow($camille->getAccount(), 'Vidéos', [$older], ['media' => SlideshowSettings::MEDIA_VIDEOS]);

        $crawler = $this->client->request('GET', '/publier');
        self::assertSelectorTextContains('.post-slideshows legend', 'Diaporamas');
        self::assertSelectorCount(3, '.post-slideshows input[type="checkbox"]');
        self::assertSelectorNotExists('.post-slideshows input:checked');
        self::assertSelectorExists('[data-compose-target="mediaOnly"] .post-slideshows', 'Masqué pour une publication texte.');

        /** @var array{compose_post: array<string, mixed>} $values */
        $values = $crawler->selectButton('Publier')->form()->getPhpValues();
        $values['compose_post']['caption'] = 'Nouvelle';
        $values['compose_post']['visibility'] = 'public';
        $values['compose_post']['slideshows'] = [$holidays->getPublicId(), $videos->getPublicId()];
        $this->client->request('POST', '/publier', $values, ['compose_post' => ['media' => [$this->jpeg()]]]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'La publication ne paraîtra pas dans « Vidéos »');

        $post = $this->post('Nouvelle');
        $this->em()->clear();
        $holidays = $this->reload($holidays);
        self::assertSame([$older->getPublicId(), $post->getPublicId()], SlideshowSettings::postIds($holidays->getSettings()['posts']));
        self::assertSame('2020-07-01', $holidays->getSettings()['from']);
        self::assertSame($post->getPublishedAt()->format('Y-m-d'), $holidays->getSettings()['to'], 'Période élargie jusqu’au jour de la publication.');
        self::assertSame([$older->getPublicId()], SlideshowSettings::postIds($this->reload($family)->getSettings()['posts']), 'Non coché : inchangé.');
        self::assertContains($post->getPublicId(), SlideshowSettings::postIds($this->reload($videos)->getSettings()['posts']));
    }

    public function testEditingAPostAddsAndRemovesItFromSlideshows(): void
    {
        $camille = $this->login($this->register('camille'));
        $post = $this->publish($camille->getAccount(), 'Plage');
        $other = $this->publish($camille->getAccount(), 'Forêt');
        $summer = $this->slideshow($camille->getAccount(), 'Été', [$other, $post]);
        $best = $this->slideshow($camille->getAccount(), 'Meilleures', [$other]);

        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId().'/modifier');
        self::assertSelectorExists(\sprintf('.post-slideshows input[value="%s"]:checked', $summer->getPublicId()));
        self::assertSelectorExists(\sprintf('.post-slideshows input[value="%s"]:not(:checked)', $best->getPublicId()));

        /** @var array{edit_post: array<string, mixed>} $values */
        $values = $crawler->selectButton('Enregistrer les modifications')->form()->getPhpValues();
        $values['edit_post']['slideshows'] = [$best->getPublicId()];
        $this->client->request('POST', '/p/'.$post->getPublicId().'/modifier', $values);
        self::assertResponseRedirects('/p/'.$post->getPublicId());

        $this->em()->clear();
        self::assertSame([$other->getPublicId()], SlideshowSettings::postIds($this->reload($summer)->getSettings()['posts']), 'Retirée du diaporama décoché.');
        self::assertSame([$other->getPublicId(), $post->getPublicId()], SlideshowSettings::postIds($this->reload($best)->getSettings()['posts']));
    }

    public function testNoFieldWithoutSlideshowsNorForATextPost(): void
    {
        $camille = $this->login($this->register('camille'));
        $this->client->request('GET', '/publier');
        self::assertSelectorNotExists('.post-slideshows');

        $this->slideshow($camille->getAccount(), 'Été', [$this->publish($camille->getAccount(), 'Plage')]);
        $text = self::getContainer()->get(PostComposer::class)->publish($camille->getAccount(), 'Un texte', []);
        $this->client->request('GET', '/p/'.$text->getPublicId().'/modifier');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.post-slideshows');
    }

    private function publish(Account $account, string $caption): Post
    {
        return self::getContainer()->get(PostComposer::class)->publish($account, $caption, [['file' => $this->jpeg(), 'alt' => null]]);
    }

    /**
     * @param list<Post>           $posts
     * @param array<string, mixed> $settings
     */
    private function slideshow(Account $owner, string $title, array $posts, array $settings = []): Slideshow
    {
        return self::getContainer()->get(Slideshows::class)->create($owner, $title, ['posts' => implode(',', array_map(static fn (Post $p): string => $p->getPublicId(), $posts)), Slideshow::POSTS_IN_PERIOD => true] + $settings);
    }

    private function reload(Slideshow $slideshow): Slideshow
    {
        $found = $this->em()->find(Slideshow::class, $slideshow->getId());
        self::assertInstanceOf(Slideshow::class, $found);

        return $found;
    }

    private function post(string $caption): Post
    {
        $post = self::getContainer()->get(PostRepository::class)->findOneBy(['caption' => $caption]);
        self::assertInstanceOf(Post::class, $post);

        return $post;
    }

    private function em(): \Doctrine\ORM\EntityManagerInterface
    {
        return self::getContainer()->get('doctrine.orm.entity_manager');
    }
}
