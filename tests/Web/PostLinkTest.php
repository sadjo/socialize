<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Core\Application\Post\PostLinks;
use App\Core\Domain\Account\Account;
use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\PostLink;
use App\Core\Domain\Post\Visibility;
use App\Core\Infrastructure\Doctrine\PostLinkRepository;
use App\Media\Application\PostComposer;
use App\Tests\AppWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Partage d'une publication par lien secret avec expiration : création par son autrice ou son auteur, page en lecture
 * seule pour une personne sans compte, téléchargement des originaux, révocation, expiration.
 */
final class PostLinkTest extends AppWebTestCase
{
    public function testAPrivatePostIsSharedByALinkThatExpires(): void
    {
        $camille = $this->login($this->register('camille'));
        $original = $this->jpeg(200, 250);
        $bytes = (string) file_get_contents($original->getPathname());
        $post = $this->publish($camille->getAccount(), 'Pique-nique en famille', Visibility::Private, $original);
        $links = '/p/'.$post->getPublicId().'/liens';

        // Menu de l'autrice : « Partager par lien… ».
        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertCount(1, $crawler->filter(\sprintf('.pmenu a[href="%s"]', $links)));

        // Durée hors liste : refusée.
        $crawler = $this->client->request('GET', $links);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select#post_link_days option[value="7"][selected]', '7 jours par défaut.');
        self::assertSame(['1', '7', '30', '90'], $crawler->filter('select#post_link_days option')->each(static fn (Crawler $o): string => (string) $o->attr('value')));
        /** @var array{post_link: array<string, mixed>} $values */
        $values = $crawler->selectButton('Créer le lien')->form()->getPhpValues();
        $values['post_link']['days'] = '12';
        $this->client->request('POST', $links, $values);
        self::assertResponseIsUnprocessable();
        self::assertSame([], $this->repository()->findAll());

        $before = new \DateTimeImmutable();
        $this->client->submit($this->client->request('GET', $links)->selectButton('Créer le lien')->form(['post_link[days]' => '7']));
        self::assertResponseRedirects($links);
        $crawler = $this->client->followRedirect();
        $link = $this->link();
        self::assertEqualsWithDelta($before->modify('+7 days')->getTimestamp(), $link->getExpiresAt()->getTimestamp(), 60);
        $address = 'http://localhost/lien/'.$link->getKey();
        self::assertMatchesRegularExpression('#/lien/[0-9a-f]{32}$#', $address);
        self::assertSame($address, $crawler->filter('.post-links input.post-link-url')->attr('value'));
        self::assertStringContainsString('0 visite', $crawler->filter('.post-links')->text());

        // L'autrice ouvre son lien : pas de visite comptée, « Voir dans Socialize ».
        $crawler = $this->client->request('GET', '/lien/'.$link->getKey());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists(\sprintf('a.btn.pri[href="/p/%s"]', $post->getPublicId()));
        self::assertSame(0, $this->link()->getViews());

        // Personne sans compte : lecture seule, téléchargement de l'original, et « Voir dans Socialize » qui mène
        // à la connexion.
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/lien/'.$link->getKey());
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringContainsString('Pique-nique en famille', $crawler->filter('.link-page')->text());
        self::assertStringContainsString('Camille', $crawler->filter('.link-page .pname')->text());
        self::assertCount(1, $crawler->filter('.link-page .media img'));
        self::assertCount(0, $crawler->filter('.link-page form'), 'Ni j’aime ni commentaire.');
        self::assertCount(0, $crawler->filter('.link-page .pmenu'));
        self::assertSelectorExists(\sprintf('a.btn.pri[href="/p/%s"]', $post->getPublicId()));
        self::assertSame(1, $this->link()->getViews());

        // Aperçu des messageries : titre, légende, première photo en JPEG ; le robot de WhatsApp n'est pas une visite.
        self::assertSame('Publication de Camille', $crawler->filter('meta[property="og:title"]')->attr('content'));
        self::assertSame('Pique-nique en famille', $crawler->filter('meta[property="og:description"]')->attr('content'));
        self::assertSame('http://localhost/lien/'.$link->getKey(), $crawler->filter('meta[property="og:url"]')->attr('content'));
        $image = (string) $crawler->filter('meta[property="og:image"]')->attr('content');
        self::assertSame('http://localhost/lien/'.$link->getKey().'/apercu.jpg', $image);
        $this->client->request('GET', $image);
        self::assertResponseIsSuccessful();
        self::assertSame('image/jpeg', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith("\xFF\xD8", $this->client->getInternalResponse()->getContent());
        $this->client->request('GET', '/lien/'.$link->getKey(), server: ['HTTP_USER_AGENT' => 'WhatsApp/2.23.20.0 A']);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/lien/'.$link->getKey(), server: ['HTTP_USER_AGENT' => 'facebookexternalhit/1.1 Facebot Twitterbot/1.0']);
        self::assertSame(1, $this->link()->getViews(), 'Aperçus WhatsApp et iMessage : pas de visite.');
        $download = (string) $crawler->filter(\sprintf('a[href="/lien/%s/original/0"]', $link->getKey()))->attr('href');
        self::assertNotSame('', $download);
        $this->client->request('GET', $download);
        self::assertResponseIsSuccessful();
        $disposition = (string) $this->client->getResponse()->headers->get('Content-Disposition');
        self::assertStringStartsWith('attachment;', $disposition);
        self::assertStringContainsString('socialize-'.$post->getPublicId().'-1.jpg', $disposition);
        self::assertSame('image/jpeg', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame($bytes, $this->client->getInternalResponse()->getContent(), 'Le fichier d’origine.');
        $this->client->request('GET', '/lien/'.$link->getKey().'/original/1');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertResponseRedirects('/connexion', null, 'Publication privée : la connexion d’abord.');
        $this->client->request('GET', '/lien/'.str_repeat('0', 32));
        self::assertResponseStatusCodeSame(404);

        // Un autre compte : ni la gestion des liens, ni « Voir dans Socialize » (il ne peut pas la voir).
        $this->login($this->register('leo'));
        $crawler = $this->client->request('GET', '/lien/'.$link->getKey());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.link-page a.btn.pri'));
        $this->client->request('GET', $links);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/p/'.$post->getPublicId().'/liens/'.$link->getPublicId().'/revoquer');
        self::assertResponseStatusCodeSame(404);

        // Révoqué : le lien ne s'ouvre plus.
        $this->login($camille);
        $crawler = $this->client->request('GET', $links);
        $this->client->submit($crawler->filter('.post-links form')->selectButton('Révoquer')->form());
        self::assertResponseRedirects($links);
        self::assertSame([], $this->repository()->findAll());
        $this->client->request('GET', '/lien/'.$link->getKey());
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnExpiredLinkNoLongerOpensAndIsPurged(): void
    {
        $camille = $this->login($this->register('camille'));
        $post = $this->publish($camille->getAccount(), 'Plage');
        $this->client->submit($this->client->request('GET', '/p/'.$post->getPublicId().'/liens')->selectButton('Créer le lien')->form(['post_link[days]' => '1']));
        $link = $this->link();
        $key = $link->getKey();

        // Publication publique : un visiteur qui touche « Voir dans Socialize » la voit directement.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/lien/'.$key);
        self::assertSelectorExists(\sprintf('a.btn.pri[href="/p/%s"]', $post->getPublicId()));
        $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertResponseIsSuccessful();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->createQuery('UPDATE '.PostLink::class.' l SET l.expiresAt = :past')->setParameter('past', new \DateTimeImmutable('-1 minute'))->execute();
        $em->clear();
        $this->client->request('GET', '/lien/'.$key.'/apercu.jpg');
        self::assertResponseStatusCodeSame(404, 'Plus d’aperçu non plus.');
        $this->client->request('GET', '/lien/'.$key);
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('expiré', (string) $this->client->getResponse()->getContent());

        self::getContainer()->get(PostLinks::class)->purgeExpired();
        self::assertSame([], $this->repository()->findAll());
    }

    public function testAnArchivedPostClosesItsLinksAndADeletedOneRemovesThem(): void
    {
        $camille = $this->login($this->register('camille'));
        $post = $this->publish($camille->getAccount(), 'Montagne');
        $form = $this->client->request('GET', '/p/'.$post->getPublicId().'/liens')->selectButton('Créer le lien')->form();
        $this->client->submit($form);
        $key = $this->link()->getKey();

        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        $this->client->submit($crawler->filter('.pmenu')->selectButton('Archiver')->form());
        $this->client->request('GET', '/lien/'.$key);
        self::assertResponseStatusCodeSame(404);
        $crawler = $this->client->request('GET', '/p/'.$post->getPublicId());
        self::assertCount(0, $crawler->filter('.pmenu a[href$="/liens"]'), 'Archivée : pas de partage par lien.');

        $this->client->submit($crawler->filter('.pmenu')->selectButton('Supprimer')->form());
        self::assertSame([], $this->repository()->findAll());
    }

    private function publish(Account $account, string $caption, Visibility $visibility = Visibility::Public, ?\Symfony\Component\HttpFoundation\File\UploadedFile $file = null): Post
    {
        return self::getContainer()->get(PostComposer::class)->publish($account, $caption, [['file' => $file ?? $this->jpeg(200, 250), 'alt' => null]], $visibility);
    }

    private function repository(): PostLinkRepository
    {
        return self::getContainer()->get(PostLinkRepository::class);
    }

    private function link(): PostLink
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $link = $this->repository()->findOneBy([]);
        self::assertInstanceOf(PostLink::class, $link);

        return $link;
    }
}
