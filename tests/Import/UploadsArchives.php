<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Core\Domain\Post\Post;
use App\Core\Infrastructure\Doctrine\PostRepository;
use App\Import\Instagram\Domain\ImportItem;
use App\Import\Instagram\Domain\InstagramImport;
use App\Import\Instagram\Infrastructure\Doctrine\ImportItemRepository;
use App\Import\Instagram\Infrastructure\Doctrine\InstagramImportRepository;

/**
 * Envoi d'une archive par la page d'import, comme le navigateur, et lecture de ses éléments.
 *
 * @phpstan-require-extends \App\Tests\AppWebTestCase
 */
trait UploadsArchives
{
    /**
     * Archive envoyée en un morceau par la page d'import, puis analysée.
     */
    private function upload(string $path, string $name = 'archive.zip'): InstagramImport
    {
        $token = $this->uploadToken();
        $start = $this->begin($token, (int) filesize($path), $name);
        $this->chunk($token, $start['parts'][0]['url'], 0, (string) file_get_contents($path));
        self::assertResponseIsSuccessful();
        self::getContainer()->get('doctrine')->getManager()->clear();

        return self::getContainer()->get(InstagramImportRepository::class)->findByPublicId($start['id']) ?? throw new \LogicException();
    }

    private function uploadToken(): string
    {
        $crawler = $this->client->request('GET', '/import');
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('[data-chunked-upload-token-value]')->attr('data-chunked-upload-token-value');
    }

    /**
     * @return array{id: string, show_url: string, parts: list<array{url: string, received: int}>}
     */
    private function begin(string $token, int $size, string $name = 'instagram-camille.zip'): array
    {
        $this->client->request('POST', '/import/upload', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: (string) json_encode(['parts' => [['name' => $name, 'size' => $size]]]));
        self::assertResponseIsSuccessful();

        /** @var array{id: string, show_url: string, parts: list<array{url: string, received: int}>} $start */
        $start = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $start;
    }

    private function chunk(string $token, string $url, int $offset, string $bytes): void
    {
        $this->client->request('POST', $url.'?debut='.$offset, server: ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_X_CSRF_TOKEN' => $token], content: $bytes);
    }

    private function item(InstagramImport $import, int $timestamp): ImportItem
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        foreach (self::getContainer()->get(ImportItemRepository::class)->findBy(['import' => $import->getId()]) as $item) {
            if ($item->getTakenAt()->getTimestamp() === $timestamp) {
                return $item;
            }
        }
        throw new \LogicException('Élément introuvable.');
    }

    private function post(InstagramImport $import, int $timestamp): Post
    {
        $id = $this->item($import, $timestamp)->getTargetId();
        self::assertNotNull($id, 'La publication a été importée.');

        return self::getContainer()->get(PostRepository::class)->find($id) ?? throw new \LogicException();
    }
}
