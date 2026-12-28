<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\PostSource;
use App\Core\Domain\Post\Visibility;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Import\Instagram\Domain\ItemStatus;
use App\Tests\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Publications du même jour regroupées en un carrousel : déjà parues (menu « … » d'une publication), ou à l'étape 3 d'un import.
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

    public function testAPostMenuOffersToMergeItWithTheSameDayPostsAndTheChosenCaption(): void
    {
        $this->login($this->register('camille'));
        $import = $this->importByCommand();
        $first = $this->postAt(FacebookArchive::CROSSPOST);
        $second = $this->postAt(FacebookArchive::SAME_DAY);

        $crawler = $this->client->request('GET', '/p/'.$second->getPublicId());
        $crawler = $this->client->click($crawler->filter('.pmenu')->selectLink('Regrouper avec les publications du même jour')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', '14 juin 2019');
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
        self::assertSelectorNotExists('.pmenu a[href$="/regrouper"]', 'Plus rien à regrouper ce jour-là.');
        self::assertTrue($merged->getId()->equals($this->item($import, FacebookArchive::SAME_DAY)->getTargetId()), 'Le détail de l’import mène au carrousel.');
    }

    public function testPostsThatWouldLoseSomethingAreNotProposed(): void
    {
        $camille = $this->login($this->register('camille'));
        $this->importByCommand();
        $em = self::getContainer()->get('doctrine')->getManager();

        $liked = $this->postAt(FacebookArchive::CROSSPOST);
        $other = $this->postAt(FacebookArchive::SAME_DAY);
        $this->client->request('GET', '/@'.$camille->getAccount()->getUsername().'/posts', ['depuis' => $other->getPublicId()]);
        self::assertSelectorCount(2, '.pmenu a[href$="/regrouper"]', 'Dans le flux, l’entrée n’apparaît que sur les deux publications du même jour.');

        $liked->incrementLikes();
        $em->flush();
        $this->client->request('GET', '/p/'.$other->getPublicId());
        self::assertSelectorNotExists('.pmenu a[href$="/regrouper"]', 'Un J’aime serait perdu.');
        $this->client->request('GET', '/p/'.$other->getPublicId().'/regrouper');
        self::assertResponseRedirects('/p/'.$other->getPublicId());

        $liked->decrementLikes();
        $other->edit($other->getCaption(), Visibility::Private, null, null, new \DateTimeImmutable());
        $em->flush();
        $this->client->request('GET', '/p/'.$liked->getPublicId());
        self::assertSelectorNotExists('.pmenu a[href$="/regrouper"]', 'Une photo privée ne rejoint jamais une publication publique.');

        // Publication d'un autre compte : introuvable.
        $this->login($this->register('dominique'));
        $this->client->request('GET', '/p/'.$liked->getPublicId().'/regrouper');
        self::assertResponseStatusCodeSame(404);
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
