<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\PostSource;
use App\Core\Domain\Post\Visibility;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Import\Instagram\Domain\ItemStatus;
use App\Media\Application\MergePosts;
use App\Media\Application\MergePostsHandler;
use App\Tests\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Publications du même jour regroupées en un carrousel : déjà parues (outil « Regrouper »), ou à l'étape 3 d'un import.
 * L'archive Facebook de test compte deux publications le 14 juin 2019 : un carrousel de deux photos et une photo.
 */
final class SameDayMergeTest extends AppWebTestCase
{
    use UploadsArchives;

    private string $facebook;

    protected function setUp(): void
    {
        parent::setUp();
        $this->facebook = FacebookArchive::build(fn (): UploadedFile => $this->jpeg(400, 500));
    }

    protected function tearDown(): void
    {
        @unlink($this->facebook);
        parent::tearDown();
    }

    public function testPublishedPostsOfTheSameDayBecomeOneCarouselWithTheChosenCaption(): void
    {
        $this->login($this->register('camille'));
        $import = $this->importByCommand();
        $first = $this->postAt(FacebookArchive::CROSSPOST);
        $second = $this->postAt(FacebookArchive::SAME_DAY);

        $crawler = $this->client->request('GET', '/regrouper');
        self::assertSelectorTextContains('#jours h2', '1 jour à regrouper');
        self::assertSelectorTextContains('#jours', '14 juin 2019');
        self::assertSelectorTextContains('#jours', '2 publications · 3 médias');

        $crawler = $this->client->click($crawler->filter('#jours')->selectLink('Regrouper')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, 'input[name="merge_posts[posts][]"][checked]');
        self::assertSelectorCount(2, 'input[data-merge-captions-target="choice"]', 'Une case par légende.');
        self::assertSame("Été à Biarritz #surf 🌊\n\nLe soir, au phare", $crawler->filter('textarea[name="merge_posts[caption]"]')->text(normalizeWhitespace: false), 'Légendes mises bout à bout, séparées par une ligne vide.');

        $this->client->submit($crawler->selectButton('Regrouper en un carrousel')->form(['merge_posts[caption]' => 'Une journée à Biarritz']));
        self::assertResponseRedirects('/p/'.$first->getPublicId(), message: 'La plus ancienne reçoit tout.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', '2 publications regroupées');

        $posts = self::getContainer()->get(PostRepository::class);
        $merged = $posts->find($first->getId()) ?? throw new \LogicException();
        self::assertSame('Une journée à Biarritz', $merged->getCaption());
        self::assertCount(3, $merged->getMedia());
        self::assertSame([0, 1, 2], array_map(static fn ($m): int => $m->getPosition(), $merged->getMedia()->toArray()));
        self::assertNull($posts->find($second->getId()), 'L’autre publication est supprimée.');
        $this->client->request('GET', '/p/'.$merged->getPublicId());
        self::assertSelectorCount(3, '.media [data-lightbox-src]', 'Les trois médias s’affichent, leurs fichiers n’ont pas bougé.');
        self::assertTrue($merged->getId()->equals($this->item($import, FacebookArchive::SAME_DAY)->getTargetId()), 'Le détail de l’import mène au carrousel.');

        $this->client->request('GET', '/regrouper');
        self::assertSelectorTextContains('#jours', 'Aucun jour ne compte plusieurs publications');
    }

    public function testPostsThatWouldLoseSomethingAreNotProposed(): void
    {
        $this->login($this->register('camille'));
        $this->importByCommand();
        $em = self::getContainer()->get('doctrine')->getManager();

        $liked = $this->postAt(FacebookArchive::CROSSPOST);
        $liked->incrementLikes();
        $em->flush();
        $this->client->request('GET', '/regrouper');
        self::assertSelectorTextContains('#jours', 'Aucun jour', 'Un J’aime serait perdu.');

        $liked->decrementLikes();
        $other = $this->postAt(FacebookArchive::SAME_DAY);
        $other->edit($other->getCaption(), Visibility::Public, null, null, new \DateTimeImmutable());
        $em->flush();
        $this->client->request('GET', '/regrouper');
        self::assertSelectorTextContains('#jours', 'Aucun jour', 'Une photo privée ne rejoint jamais une publication publique.');

        // Adresse forgée : refusée aussi.
        $this->client->request('GET', '/regrouper/jour', ['p' => $liked->getPublicId().','.$other->getPublicId()]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testEveryDayCanBeMergedAtOnceInTheBackground(): void
    {
        $camille = $this->login($this->register('camille'));
        $this->importByCommand();
        $crawler = $this->client->request('GET', '/regrouper');
        $this->client->submit($crawler->selectButton('Tout regrouper')->form());
        // Lue avant la redirection : le noyau (et la file en mémoire) repart de zéro à la requête suivante.
        /** @var InMemoryTransport $queue */
        $queue = self::getContainer()->get('messenger.transport.async');
        $messages = array_values(array_filter(array_map(static fn (Envelope $e): object => $e->getMessage(), $queue->getSent()), static fn (object $m): bool => $m instanceof MergePosts));
        self::assertCount(1, $messages);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Regroupement de 1 jours lancé');
        self::getContainer()->get(MergePostsHandler::class)($messages[0]);

        $posts = self::getContainer()->get(PostRepository::class)->findBy(['account' => $camille->getAccount()->getId(), 'source' => PostSource::FacebookImport]);
        self::assertCount(2, $posts, 'Trois publications, dont deux du même jour : il en reste deux.');
        $merged = array_find($posts, static fn (Post $p): bool => 3 === $p->getMedia()->count());
        self::assertInstanceOf(Post::class, $merged);
        self::assertSame("Été à Biarritz #surf 🌊\n\nLe soir, au phare", $merged->getCaption());
    }

    public function testPostsOfTheSameDayCanBeGroupedBeforeTheImport(): void
    {
        $this->login($this->register('camille'));
        $import = $this->upload($this->facebook, 'facebook-camille.zip');
        $crawler = $this->client->request('GET', '/import/'.$import->getPublicId());
        self::assertSelectorTextContains('#regroupements', '14 juin 2019');
        self::assertSelectorTextContains('#regroupements', '2 publications · 3 médias');

        $crawler = $this->client->click($crawler->filter('#regroupements')->selectLink('Regrouper')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, 'input[name="merge_posts[posts][]"][checked]');
        $this->client->submit($crawler->selectButton('Regrouper en un carrousel')->form(['merge_posts[caption]' => 'Biarritz']));
        self::assertResponseRedirects('/import/'.$import->getPublicId().'#regroupements');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#regroupements', 'Carrousel de 2 publications');
        $member = $this->item($import, FacebookArchive::SAME_DAY);
        self::assertSelectorNotExists(\sprintf('select[name="choix[%s]"]', $member->getPublicId()), 'La visibilité est celle de la première publication du jour.');

        $this->client->submit($crawler->selectButton('Lancer l’import')->form(['import_options[placement]' => 'public_quiet']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('h2', 'Import terminé');

        $post = $this->post($import, FacebookArchive::CROSSPOST);
        self::assertSame('Biarritz', $post->getCaption());
        self::assertCount(3, $post->getMedia(), 'Les médias de la publication du soir suivent.');
        $member = $this->item($import, FacebookArchive::SAME_DAY);
        self::assertSame(ItemStatus::Imported, $member->getStatus());
        self::assertTrue($post->getId()->equals($member->getTargetId()));
        self::assertCount(2, self::getContainer()->get(PostRepository::class)->findBy(['source' => PostSource::FacebookImport]), 'Une publication de moins.');
    }

    public function testAllDaysCanBeGroupedAtOnceBeforeTheImportAndAGroupCanBeUndone(): void
    {
        $this->login($this->register('camille'));
        $import = $this->upload($this->facebook, 'facebook-camille.zip');
        $crawler = $this->client->request('GET', '/import/'.$import->getPublicId());
        $this->client->submit($crawler->filter('form#regrouper-tout')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', '1 jours regroupés');
        $lead = $this->item($import, FacebookArchive::CROSSPOST);
        self::assertTrue($lead->isGroupLead());
        self::assertSame("Été à Biarritz #surf 🌊\n\nLe soir, au phare", $lead->getGroupCaption());
        self::assertTrue($this->item($import, FacebookArchive::SAME_DAY)->isGroupMember());

        $crawler = $this->client->request('GET', '/import/'.$import->getPublicId().'/regrouper/2019-06-14/post');
        $this->client->submit($crawler->selectButton('Annuler ce regroupement')->form());
        self::assertFalse($this->item($import, FacebookArchive::CROSSPOST)->isGroupLead());
        self::assertFalse($this->item($import, FacebookArchive::SAME_DAY)->isGroupMember());
    }

    private function importByCommand(): \App\Import\Instagram\Domain\InstagramImport
    {
        $console = new Application(self::$kernel ?? self::bootKernel());
        $tester = new CommandTester($console->find('app:import:archive'));
        $tester->execute(['identifier' => 'camille', 'archives' => [$this->facebook], '--visibility' => 'private']);
        $tester->assertCommandIsSuccessful();
        self::getContainer()->get('doctrine')->getManager()->clear();

        return self::getContainer()->get(\App\Import\Instagram\Infrastructure\Doctrine\InstagramImportRepository::class)->findOneBy([]) ?? throw new \LogicException();
    }

    private function postAt(int $timestamp): Post
    {
        foreach (self::getContainer()->get(PostRepository::class)->findBy(['source' => PostSource::FacebookImport]) as $post) {
            if ($post->getOriginalCreatedAt()?->getTimestamp() === $timestamp) {
                return $post;
            }
        }
        throw new \LogicException('Publication introuvable.');
    }
}
