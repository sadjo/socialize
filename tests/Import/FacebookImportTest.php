<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\PostSource;
use App\Core\Domain\Post\Visibility;
use App\Core\Domain\Story\Story;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Core\Infrastructure\Doctrine\StoryRepository;
use App\Import\Instagram\Domain\ArchiveSource;
use App\Import\Instagram\Domain\ImportStatus;
use App\Import\Instagram\Domain\ItemStatus;
use App\Import\Instagram\Domain\Placement;
use App\Tests\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Import d'une archive Facebook, et reconnaissance des publications déjà présentes sous une autre forme
 * (repost automatique entre Instagram et Facebook).
 */
final class FacebookImportTest extends AppWebTestCase
{
    use UploadsArchives;

    private string $facebook;
    private string $instagram;

    protected function setUp(): void
    {
        parent::setUp();
        $photo = fn (): UploadedFile => $this->jpeg(400, 500);
        $this->facebook = FacebookArchive::build($photo);
        $this->instagram = InstagramArchive::build($photo);
    }

    protected function tearDown(): void
    {
        @unlink($this->facebook);
        @unlink($this->instagram);
        parent::tearDown();
    }

    public function testAFacebookArchiveIsRecognisedAndImported(): void
    {
        $this->login($this->register('camille'));
        $import = $this->upload($this->facebook, 'facebook-camille.zip');
        self::assertSame(ImportStatus::Ready, $import->getStatus());
        self::assertSame(ArchiveSource::Facebook, $import->getSource(), 'Archive reconnue à ses fichiers.');
        self::assertSame(3, $import->getCounts()['posts'], 'Statut texte et lien partagé ignorés.');
        self::assertSame(1, $import->getCounts()['stories']);
        self::assertSame(0, $import->getCounts()['probable']);

        $crawler = $this->client->request('GET', '/import/'.$import->getPublicId());
        self::assertSelectorTextContains('h1', 'Import Facebook');
        self::assertSelectorTextNotContains('.kpis', 'archivées', 'Facebook n’a pas de publications archivées.');
        self::assertSelectorTextContains('.map', 'attachments[].data[].media.uri');
        self::assertSelectorCount(3, '#publications .import-item');
        self::assertSelectorNotExists('#publications .chip', 'Rien n’est déjà présent sur ce compte neuf.');

        $this->client->submit($crawler->selectButton('Lancer l’import')->form(['import_options[placement]' => 'public_quiet']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('h2', 'Import terminé');

        $beach = $this->post($import, FacebookArchive::BEACH);
        self::assertSame(PostSource::FacebookImport, $beach->getSource());
        self::assertTrue($beach->isImported());
        self::assertSame('Plage du Port-Vieux', $beach->getCaption());
        self::assertCount(2, $beach->getMedia());
        self::assertSame(FacebookArchive::BEACH, $beach->getOriginalCreatedAt()?->getTimestamp(), 'Date d’origine conservée.');
        $exif = $beach->getCover()?->getExif() ?? [];
        self::assertSame('Apple', $exif['facebook-camera_make'] ?? null, 'EXIF de l’archive gardé sur l’original.');
        self::assertArrayNotHasKey('facebook-upload_ip', $exif, 'L’adresse IP d’envoi n’est jamais gardée.');

        self::assertSame('Été à Biarritz #surf 🌊', $this->post($import, FacebookArchive::CROSSPOST)->getCaption(), 'Encodage réparé.');

        $story = self::getContainer()->get(StoryRepository::class)->find($this->item($import, FacebookArchive::STORY)->getTargetId() ?? throw new \LogicException());
        self::assertInstanceOf(Story::class, $story);
        self::assertSame('Coucher de soleil', $story->getText());
        self::assertFalse($story->isActive(new \DateTimeImmutable()), 'Une story importée rejoint les archives.');

        $this->client->request('GET', '/p/'.$beach->getPublicId());
        self::assertSelectorTextContains('.pbody .ago', 'publié à l’origine sur Facebook le 20 mai 2020');

        $this->client->request('GET', '/import');
        self::assertSelectorTextContains('.zip', 'Facebook');
    }

    public function testAPostRepostedFromAnImportedInstagramArchiveIsProposedAsAlreadyPresent(): void
    {
        $camille = $this->login($this->register('camille'));
        $this->importByCommand($this->instagram);
        $summer = $this->postAt(InstagramArchive::SUMMER, PostSource::InstagramImport);

        $import = $this->upload($this->facebook, 'facebook-camille.zip');
        self::assertSame(1, $import->getCounts()['probable']);
        $crosspost = $this->item($import, FacebookArchive::CROSSPOST);
        self::assertTrue($crosspost->isProbableDuplicate());
        self::assertSame(ItemStatus::Pending, $crosspost->getStatus(), 'Le choix reste modifiable.');
        self::assertSame(Placement::Skip, $crosspost->getChoice());
        self::assertTrue($summer->getId()->equals($crosspost->getDuplicateOf()));
        self::assertFalse($this->item($import, FacebookArchive::SAME_DAY)->isProbableDuplicate(), 'Même jour, autre légende : pas un doublon.');
        self::assertFalse($this->item($import, FacebookArchive::BEACH)->isProbableDuplicate());

        $crawler = $this->client->request('GET', '/import/'.$import->getPublicId());
        self::assertAnySelectorTextContains('.note', '1 publication semble déjà présente');
        self::assertSelectorTextContains('#publications .chip', 'Déjà présente');
        self::assertSelectorExists('#publications a[href="/p/'.$summer->getPublicId().'"]', 'Lien vers la publication existante.');
        self::assertSelectorExists(\sprintf('select[name="choix[%s]"] option[value="skip"][selected]', $crosspost->getPublicId()));

        $this->client->submit($crawler->selectButton('Lancer l’import')->form(['import_options[placement]' => 'public_quiet']));
        $this->client->followRedirect();
        self::assertSame(ItemStatus::Skipped, $this->item($import, FacebookArchive::CROSSPOST)->getStatus());
        self::assertSelectorTextContains('#detail', 'Déjà présente : non importée');
        self::assertSelectorExists('#detail a[href="/p/'.$summer->getPublicId().'"]');
        self::assertCount(2, self::getContainer()->get(PostRepository::class)->findBy(['account' => $camille->getAccount()->getId(), 'source' => PostSource::FacebookImport]), 'Seules les deux publications propres à Facebook sont créées.');
    }

    public function testAPostProposedAsAlreadyPresentCanStillBeImported(): void
    {
        $this->login($this->register('camille'));
        $this->importByCommand($this->instagram);
        $import = $this->upload($this->facebook, 'facebook-camille.zip');
        $crosspost = $this->item($import, FacebookArchive::CROSSPOST);

        $crawler = $this->client->request('GET', '/import/'.$import->getPublicId());
        $this->client->submit($crawler->selectButton('Lancer l’import')->form([
            'import_options[placement]' => 'public_quiet',
            'choix['.$crosspost->getPublicId().']' => 'private',
        ]));
        $this->client->followRedirect();

        $post = $this->post($import, FacebookArchive::CROSSPOST);
        self::assertSame(Visibility::Private, $post->getVisibility(), 'Le choix de la personne l’emporte.');
        self::assertSame(PostSource::FacebookImport, $post->getSource());
    }

    public function testAnInstagramArchiveImportedAfterFacebookRecognisesTheReposts(): void
    {
        $this->login($this->register('camille'));
        $this->importByCommand($this->facebook);
        $repost = $this->postAt(FacebookArchive::CROSSPOST, PostSource::FacebookImport);

        $import = $this->upload($this->instagram, 'instagram-camille.zip');
        self::assertSame(ArchiveSource::Instagram, $import->getSource());
        $summer = $this->item($import, InstagramArchive::SUMMER);
        self::assertTrue($summer->isProbableDuplicate(), 'La publication d’origine est reconnue dans l’autre sens aussi.');
        self::assertTrue($repost->getId()->equals($summer->getDuplicateOf()));
        self::assertFalse($this->item($import, InstagramArchive::WINTER)->isProbableDuplicate());
    }

    public function testReimportingTheSameFacebookArchiveCreatesNoDuplicate(): void
    {
        $this->register('camille');
        $this->importByCommand($this->facebook);
        $tester = $this->importByCommand($this->facebook);
        self::assertStringContainsString('Archive Facebook', $tester->getDisplay());
        self::assertStringContainsString('4 éléments déjà importés', $tester->getDisplay());
        self::assertCount(3, self::getContainer()->get(PostRepository::class)->findBy(['source' => PostSource::FacebookImport]));
    }

    private function importByCommand(string $archive): CommandTester
    {
        $console = new Application(self::$kernel ?? self::bootKernel());
        $tester = new CommandTester($console->find('app:import:archive'));
        $tester->execute(['identifier' => 'camille', 'archives' => [$archive], '--visibility' => 'private']);
        $tester->assertCommandIsSuccessful();
        self::getContainer()->get('doctrine')->getManager()->clear();

        return $tester;
    }

    private function postAt(int $timestamp, PostSource $source): Post
    {
        foreach (self::getContainer()->get(PostRepository::class)->findBy(['source' => $source]) as $post) {
            if ($post->getOriginalCreatedAt()?->getTimestamp() === $timestamp) {
                return $post;
            }
        }
        throw new \LogicException('Publication introuvable.');
    }
}
