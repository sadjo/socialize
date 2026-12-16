<?php

declare(strict_types=1);

namespace App\Core\Infrastructure\Doctrine;

use App\Core\Domain\Post\Post;
use App\Core\Domain\Post\PostLink;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<PostLink>
 */
final class PostLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PostLink::class);
    }

    /**
     * Lien de cette clé, s'il n'a pas expiré et que sa publication se montre encore (ni archivée, ni en attente).
     */
    public function findOpen(string $key, \DateTimeImmutable $now): ?PostLink
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $key)) {
            return null;
        }
        $link = $this->findOneBy(['key' => $key]);
        if (!$link instanceof PostLink || !$link->opensWith($key) || $link->isExpired($now)) {
            return null;
        }
        $post = $link->getPost();

        return $post->isArchived() || $post->isPending() ? null : $link;
    }

    /**
     * Liens encore valables d'une publication, du plus récent au plus ancien.
     *
     * @return list<PostLink>
     */
    public function activeFor(Post $post, \DateTimeImmutable $now): array
    {
        /* @var list<PostLink> */
        return $this->createQueryBuilder('l')
            ->where('l.post = :post')
            ->andWhere('l.expiresAt > :now')
            ->setParameter('post', $post->getId(), UuidType::NAME)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->orderBy('l.createdAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function countActiveFor(Post $post, \DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.post = :post')
            ->andWhere('l.expiresAt > :now')
            ->setParameter('post', $post->getId(), UuidType::NAME)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Supprime les liens expirés ; renvoie leur nombre.
     */
    public function deleteExpired(\DateTimeImmutable $now): int
    {
        return $this->createQueryBuilder('l')
            ->delete()
            ->where('l.expiresAt <= :now')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }
}
